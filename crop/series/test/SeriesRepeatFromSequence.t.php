<?php
namespace series;

/**
 * Une intervention répétée d'un itinéraire technique pose toutes ses occurrences dans la série qui en nait
 * (`RepeatLib::createForSeries()`), de la semaine de départ à la dernière, à chaque fréquence.
 *
 * Lancement : dev/test package=series file=SeriesRepeatFromSequence
 */
class SeriesRepeatFromSequenceTest extends SeriesFixtureTest {

	/** Les semaines des interventions qu'une fertilisation répétée de l'itinéraire donne à la série créée par l'API. */
	private function getWeeks(string $frequency, int $weekStart, int $weekStop): array {

		$eSequence = $this->createSequence(1, 'Itinéraire répété '.uniqid());
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_FERTILISATION, $weekStart);

		// En direct : le décor ne pose qu'une intervention ponctuelle, sans la passer en répétition
		\sequence\Flow::model()->update($eFlow, [
			'weekOnly' => NULL, 'yearOnly' => NULL,
			'weekStart' => $weekStart, 'yearStart' => 0, 'weekStop' => $weekStop, 'yearStop' => 0,
			'frequency' => $frequency,
		]);

		$create = $this->callApi('POST', 'series', body: ['season' => 2026, 'sequence' => $eSequence['id'], 'lengthTarget' => 25]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		return Task::model()
			->whereSeries(new Series(['id' => $create['body']['id']]))
			->whereRepeat('!=', NULL)
			->sort(['plannedWeek' => SORT_ASC])
			->getColumn('plannedWeek');

	}

	public function testEveryOccurrenceIsCreated(): void {

		if($this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		$this->assertEquals(['2026-W20', '2026-W21', '2026-W22', '2026-W23'], $this->getWeeks(\sequence\Flow::W1, 20, 23), 'chaque semaine');
		$this->assertEquals(['2026-W20', '2026-W22', '2026-W24', '2026-W26'], $this->getWeeks(\sequence\Flow::W2, 20, 27), 'toutes les deux semaines, la dernière avant la fin');
		$this->assertEquals(['2026-W20', '2026-W23', '2026-W26'], $this->getWeeks(\sequence\Flow::W3, 20, 28), 'toutes les trois semaines');
		$this->assertEquals(['2026-W20', '2026-W24', '2026-W28'], $this->getWeeks(\sequence\Flow::W4, 20, 30), 'toutes les quatre semaines');
		// Du mercredi 13 mai 2026 : les 13 juin et 13 juillet
		$this->assertEquals(['2026-W20', '2026-W24', '2026-W29'], $this->getWeeks(\sequence\Flow::M1, 20, 30), 'chaque mois');

	}

	public function testAShortRepeatStopsOnItsLastWeek(): void {

		if($this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		$this->assertEquals(['2026-W20', '2026-W21'], $this->getWeeks(\sequence\Flow::W1, 20, 21), 'deux semaines, deux interventions');

	}

}
?>

<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Décaler des interventions décale aussi la récolte prévue de leurs séries : les deux tiennent ensemble ou pas du tout, par
 * la barre de sélection du plan de culture comme par « cette intervention et les suivantes ».
 *
 * Le refus vient d'une récolte étalée sur plus de deux ans : il tombe une fois les interventions décalées.
 *
 * Lancement : dev/test package=series file=SeriesShiftAtomic
 */
class SeriesShiftAtomicTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	public function setUp(): void {
		parent::setUp();
		$this->setClock($this->getSeason().'-05-14 10:00:00');
	}

	private function week(int $week): string {
		return $this->getSeason().'-W'.sprintf('%02d', $week);
	}

	/** Une série dont la plantation et la fertilisation sont à faire, et la récolte attendue ensuite. */
	private function createShiftable(): Cultivation {

		$eCultivation = $this->createCultivation($this->createSeries('Série décalée '.uniqid()), $this->createPlant());

		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->week(22));
		$this->createTask($eCultivation, ACTION_FERTILISATION, Task::TODO, $this->week(24));

		CultivationLib::updateHarvestPeriodExpected($eCultivation, strtotime(week_date_starts($this->week(30))), strtotime(week_date_starts($this->week(31))));

		return $eCultivation;

	}

	/** Les semaines prévues des interventions, puis celles de la récolte attendue. */
	private function getWeeks(Cultivation $eCultivation): array {

		return [
			Task::model()
				->select(['id', 'plannedWeek'])
				->whereSeries($eCultivation['series'])
				->sort(['id' => SORT_ASC])
				->getCollection()
				->makeArray(fn(Task $eTask) => $eTask['plannedWeek']),
			Cultivation::model()->select('harvestWeeksExpected')->whereId($eCultivation)->get()['harvestWeeksExpected']
		];

	}

	/** Le geste par la page qui le porte, pour la série de `$eCultivation`. */
	private function shift(string $gesture, Cultivation $eCultivation): \Throwable {

		if($gesture === 'selection') {

			return $this->replayPage('series/series', 'doIncrementPlannedCollection', 'POST', $this->getMember(), [
				'structure' => $this->eStructure['id'],
				'ids' => [$eCultivation['series']['id']],
				'increment' => 3,
			]);

		}

		$eTask = Task::model()
			->select('id')
			->whereSeries($eCultivation['series'])
			->wherePlannedWeek($this->week(22))
			->get();

		return $this->replayPage('series/task', 'doIncrementPlanned', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'id' => $eTask['id'],
			'mode' => 'following',
			'increment' => 3,
		]);

	}

	private function assertAllOrNothing(string $gesture): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION)) === FALSE) {
			return;
		}

		$eCultivation = $this->createShiftable();

		$thrown = $this->shift($gesture, $eCultivation);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le décalage est refusé : '.$this->describeThrown($thrown));
		$this->assertEquals(
			[[$this->week(25), $this->week(27)], [$this->week(33), $this->week(34)]],
			$this->getWeeks($eCultivation),
			'les interventions et la récolte se décalent ensemble'
		);

		$eCultivationLong = $this->createShiftable();
		$weeksLong = [$this->week(30), ($this->getSeason() + 2).'-W40'];

		// Écrite sans build(), qui refuse une récolte de plus de deux ans : des cultures plus anciennes que cette borne en portent
		Cultivation::model()->update($eCultivationLong, ['harvestWeeksExpected' => $weeksLong]);

		$thrown = $this->shift($gesture, $eCultivationLong);

		$this->assertTrue($thrown instanceof \FailAction, 'la récolte trop longue n\'arrête pas le décalage : '.$this->describeThrown($thrown));
		$this->assertTrue(str_contains($this->describeThrown($thrown), 'harvestPeriod.check'), 'le refus ne vient pas de la récolte : '.$this->describeThrown($thrown));

		$this->assertEquals(
			[[$this->week(22), $this->week(24)], $weeksLong],
			$this->getWeeks($eCultivationLong),
			'une récolte qui ne se décale pas laisse les interventions à leur semaine'
		);

	}

	public function testSelectionShiftsTasksAndHarvestTogether(): void {
		$this->assertAllOrNothing('selection');
	}

	public function testFollowingShiftsTasksAndHarvestTogether(): void {
		$this->assertAllOrNothing('following');
	}

}
?>

<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La répétition d'une intervention dans une série dupliquée.
 *
 * La copie citait la répétition de la série d'origine. « Cette intervention et toutes les suivantes », dans l'une des deux
 * séries, supprimait aussi celles de l'autre, et la copie affichait la fin de la répétition d'origine.
 *
 * Lancement : dev/test package=series file=DuplicateRepeat
 */
class DuplicateRepeatTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	private function week(int $week): string {
		return $this->getSeason().'-W'.sprintf('%02d', $week);
	}

	/** Une intervention répétée chaque semaine, de la semaine 20 à la semaine 23, dans `$eCultivation` ou hors série. */
	private function createTaskRepeated(Cultivation $eCultivation): Task {

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => $eCultivation->empty() ? new Series() : $eCultivation['series'],
			'cultivation' => $eCultivation,
			'plant' => $eCultivation->empty() ? new \plant\Plant() : $eCultivation['plant'],
			'action' => $this->getAction(ACTION_PLANTATION),
			'methods' => [],
			'category' => $this->getCategoryCulture(),
			'status' => Task::TODO,
			'plannedWeek' => $this->week(20),
			'plannedDate' => NULL,
			'repeatMaster' => new Repeat([
				'frequency' => Repeat::W1,
				'stop' => $this->week(23)
			]),
		]);

		TaskLib::create($eTask);

		return $eTask;

	}

	private function duplicate(Series $eSeries, int $season, int $taskInterval): Series {

		$cSeriesNew = SeriesLib::duplicateCollection(
			Series::model()
				->select(Series::getSelection())
				->whereId($eSeries)
				->getCollection(),
			$season,
			new \Collection([$this->getAction(ACTION_PLANTATION)]),
			1,
			[
				'name' => [$eSeries['id'] => ['Copie']],
				'taskInterval' => [$eSeries['id'] => [$taskInterval]],
			],
			FALSE
		);

		$this->assertEquals(1, $cSeriesNew->count(), 'la duplication rend sa copie');

		return $cSeriesNew->first();

	}

	private function getTasks(Series $eSeries): \Collection {

		return Task::model()
			->select(['id', 'plannedWeek', 'repeat' => ['series', 'cultivation', 'start', 'current', 'stop', 'completed']])
			->whereSeries($eSeries)
			->sort(['plannedWeek' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	private function getWeeks(Series $eSeries): array {
		return $this->getTasks($eSeries)->makeArray(fn(Task $eTask) => $eTask['plannedWeek']);
	}

	/** « Cette intervention et toutes les suivantes », par la page, sur celle de la semaine `$week`. */
	private function deleteFollowing(Series $eSeries, string $week): void {

		$eTask = $this->getTasks($eSeries)->find(fn(Task $eTask) => $eTask['plannedWeek'] === $week, limit: 1, default: new Task());

		$thrown = $this->replayPage('series/task', 'doDeleteRepeat', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'id' => $eTask['id'],
			'origin' => 'serie',
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la suppression est refusée : '.$this->describeThrown($thrown));

	}

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION));
	}

	/** La copie a sa répétition, décalée comme ses interventions, et l'origine garde la sienne. */
	public function testCopyHasItsOwnRepeat(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Série répétée'));
		$eTask = $this->createTaskRepeated($eCultivation);

		$eSeriesNew = $this->duplicate($eCultivation['series'], $this->getSeason() + 1, 2);

		$cTaskNew = $this->getTasks($eSeriesNew);

		$this->assertEquals(4, $cTaskNew->count(), 'les quatre interventions sont copiées');
		$this->assertEquals(1, count(array_unique($cTaskNew->makeArray(fn(Task $eTask) => $eTask['repeat']['id']))), 'une seule répétition les tient');

		$eRepeatNew = $cTaskNew->first()['repeat'];

		$this->assertFalse($eRepeatNew->is($eTask['repeat']), 'ce n\'est pas celle de l\'origine');
		$this->assertTrue($eRepeatNew['series']->is($eSeriesNew), 'elle est rattachée à la copie');
		$this->assertTrue($eRepeatNew['cultivation']->notEmpty(), 'et à une culture');
		$this->assertFalse($eRepeatNew['cultivation']->is($eCultivation), 'celle de la copie');
		$this->assertEquals($cTaskNew->last()['plannedWeek'], $eRepeatNew['stop'], 'elle finit la semaine de la dernière intervention copiée');
		$this->assertTrue($eRepeatNew['completed'], 'elle ne pose plus rien');

		$this->assertTrue($this->getTasks($eCultivation['series'])->first()['repeat']->is($eTask['repeat']), 'l\'origine garde la sienne');
		$this->assertEquals($this->week(23), $this->getTasks($eCultivation['series'])->first()['repeat']['stop'], 'avec sa fin');

	}

	/** Ce que la répétition porte suit dans la copie, hors ce qui la situe dans sa série et dans le temps. */
	public function testTheCopyKeepsWhatTheRepeatCarries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Série répétée'));
		$eTask = $this->createTaskRepeated($eCultivation);

		// Le décor remplit la répétition sans passer par le formulaire de l'intervention, que le cas n'éprouve pas
		Repeat::model()->update($eTask['repeat'], [
			'description' => 'Tous les trois rangs',
			'timeExpected' => 1.5,
			'toolsQuantity' => ['12' => 3],
			'toolsRemoved' => [12],
		]);

		$eSeriesNew = $this->duplicate($eCultivation['series'], $this->getSeason(), 1);

		$properties = array_values(array_diff(
			Repeat::model()->getProperties(),
			['id', 'series', 'season', 'cultivation', 'start', 'current', 'stop', 'discrete', 'createdAt', 'createdBy']
		));

		$eRepeat = Repeat::model()->select($properties)->whereId($eTask['repeat'])->get();
		$eRepeatNew = Repeat::model()->select($properties)->whereSeries($eSeriesNew)->get();

		$this->assertEquals('Tous les trois rangs', $eRepeatNew['description'], 'la description suit');
		$this->assertEquals([12], $eRepeatNew['toolsRemoved'], 'le matériel retiré aussi');

		foreach($properties as $property) {

			$value = $eRepeat[$property];
			$valueNew = $eRepeatNew[$property];

			$this->assertEquals(
				$value instanceof \Element ? ($value['id'] ?? NULL) : $value,
				$valueNew instanceof \Element ? ($valueNew['id'] ?? NULL) : $valueNew,
				'`'.$property.'` suit dans la copie'
			);

		}

	}

	/** Dans un sens comme dans l'autre, la suppression ne sort pas de la série où elle est demandée. */
	public function testDeletingStaysInItsSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Série répétée'));
		$this->createTaskRepeated($eCultivation);

		$eSeriesNew = $this->duplicate($eCultivation['series'], $this->getSeason(), 1);

		$weeks = [$this->week(20), $this->week(21), $this->week(22), $this->week(23)];
		$weeksNew = [$this->week(21), $this->week(22), $this->week(23), $this->week(24)];

		$this->assertEquals($weeksNew, $this->getWeeks($eSeriesNew), 'la copie est décalée d\'une semaine');

		$this->deleteFollowing($eSeriesNew, $this->week(23));

		$this->assertEquals([$this->week(21), $this->week(22)], $this->getWeeks($eSeriesNew), 'la copie perd les deux dernières');
		$this->assertEquals($weeks, $this->getWeeks($eCultivation['series']), 'l\'origine garde les siennes');

		$this->deleteFollowing($eCultivation['series'], $this->week(21));

		$this->assertEquals([$this->week(20)], $this->getWeeks($eCultivation['series']), 'l\'origine ne garde que la première');
		$this->assertEquals([$this->week(21), $this->week(22)], $this->getWeeks($eSeriesNew), 'la copie ne perd rien de plus');

	}

	/** Une série dupliquée avant ce correctif partage la répétition de l'origine : la suppression se borne quand même à la série. */
	public function testASharedRepeatIsBoundedToTheSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Série répétée'));
		$eTask = $this->createTaskRepeated($eCultivation);

		$eSeriesNew = $this->duplicate($eCultivation['series'], $this->getSeason(), 1);

		// Écrit sans build() : c'est l'état qu'une ancienne copie a laissé en base, qu'aucun formulaire ne produit
		Task::model()
			->whereSeries($eSeriesNew)
			->update(['repeat' => $eTask['repeat']]);

		$this->deleteFollowing($eCultivation['series'], $this->week(20));

		$this->assertEquals([], $this->getWeeks($eCultivation['series']), 'l\'origine perd ses quatre interventions');
		$this->assertEquals([$this->week(21), $this->week(22), $this->week(23), $this->week(24)], $this->getWeeks($eSeriesNew), 'la copie garde les siennes');

		// Et une copie de cette copie se refait une répétition sur sa propre culture
		$eSeriesLast = $this->duplicate($eSeriesNew, $this->getSeason(), 0);

		$this->assertTrue($this->getTasks($eSeriesLast)->first()['repeat']['series']->is($eSeriesLast), 'la copie d\'une copie a sa répétition');

	}

	/** Hors série, la suppression emporte toujours les interventions suivantes. */
	public function testARepeatWithoutSeriesStillDeletesTheFollowing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskRepeated(new Cultivation());

		RepeatLib::createForWeek($this->eStructure, $this->week(21));
		RepeatLib::createForWeek($this->eStructure, $this->week(22));

		$this->assertEquals(3, Task::model()->whereRepeat($eTask['repeat'])->count(), 'trois semaines posées');

		$thrown = $this->replayPage('series/task', 'doDeleteRepeat', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'id' => $eTask['id'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la suppression est refusée : '.$this->describeThrown($thrown));
		$this->assertEquals(0, Task::model()->whereRepeat($eTask['repeat'])->count(), 'les trois sont supprimées');

	}

}
?>

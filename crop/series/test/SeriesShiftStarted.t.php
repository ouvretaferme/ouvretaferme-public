<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Glisser une série entamée sur le plan de culture : ce qui est fait reste à sa semaine, ce qui est à faire et la récolte
 * attendue se décalent. Le ruban se saisit tant qu'il reste quelque chose à décaler, et ses bords montrent pendant le geste
 * la place que la série aura une fois décalée.
 *
 * L'armement du geste et son dessin se jugent dans Chrome.
 *
 * Lancement : dev/test package=series file=SeriesShiftStarted
 */
class SeriesShiftStartedTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;
	use \util\ScreenNodeFixture;

	public function setUp(): void {
		parent::setUp();
		$this->setClock($this->getSeason().'-05-14 10:00:00');
	}

	private function requireDecor(): bool {

		return (
			$this->requireMember() and
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_SEMIS_PEPINIERE) and
			$this->requireAction(ACTION_FERTILISATION) and
			$this->requireAction(ACTION_RECOLTE)
		);

	}

	private function week(int $week): string {
		return $this->getSeason().'-W'.sprintf('%02d', $week);
	}

	/**
	 * Une série aux interventions données, `[action, faite, semaine]`, et sa récolte attendue de la première à la dernière
	 * semaine de `$harvest`.
	 */
	private function createShiftable(array $tasks, array $harvest = [], bool $perennial = FALSE): Cultivation {

		$name = 'Série décalée '.uniqid();
		$eCultivation = $this->createCultivation($perennial ? $this->createSeriesPerennial($name) : $this->createSeries($name), $this->createPlant());

		foreach($tasks as [$actionFqn, $done, $week]) {
			$this->createTask($eCultivation, $actionFqn, $done ? Task::DONE : Task::TODO, ($week === NULL) ? NULL : $this->week($week));
		}

		if($harvest !== []) {
			CultivationLib::updateHarvestPeriodExpected($eCultivation, strtotime(week_date_starts($this->week($harvest[0]))), strtotime(week_date_starts($this->week($harvest[1]))));
		}

		return $eCultivation;

	}

	private function shift(array $cultivations, int $increment): \Throwable {

		return $this->replayPage('series/series', 'doIncrementPlannedCollection', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'ids' => array_map(fn(Cultivation $eCultivation) => $eCultivation['series']['id'], $cultivations),
			'increment' => $increment,
		]);

	}

	/** Les semaines de la série : faites, prévues, puis celles de la récolte attendue. */
	private function getWeeks(Cultivation $eCultivation): array {

		$cTask = Task::model()
			->select(['id', 'status', 'plannedWeek', 'doneWeek'])
			->whereSeries($eCultivation['series'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		return [
			$cTask->find(fn(Task $eTask) => $eTask['status'] === Task::DONE)->makeArray(fn(Task $eTask) => $eTask['doneWeek']),
			$cTask->find(fn(Task $eTask) => $eTask['status'] === Task::TODO)->makeArray(fn(Task $eTask) => $eTask['plannedWeek']),
			Cultivation::model()->select('harvestWeeksExpected')->whereId($eCultivation)->get()['harvestWeeksExpected']
		];

	}

	// Le ruban de la série sur le plan de culture, et la ligne qui le porte
	private function getTrack(Cultivation $eCultivation): \Dom\Element {

		$season = $this->getSeason();

		\work\ActionLib::getMainByStructure($this->eStructure);

		$ccCultivation = CultivationLib::getForArea($this->eStructure, $season, \structure\Member::PLANT, [$eCultivation['series']['id']]);
		CultivationLib::fillHarvestedByWeek($this->eStructure, $season, $ccCultivation);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new CultivationUi()->displayByArea($season, $this->eStructure, $ccCultivation).'</body>', LIBXML_NOERROR)
			->querySelector('.series-item-planning-timeline:has(.series-item-timeline-event-full)');

	}

	private function getBar(\Dom\Element $track): \Dom\Element {
		return $track->querySelector('.series-item-timeline-event-full');
	}

	/** Une série entamée se décale avec une série qui ne l'est pas, dans la même sélection, en avant puis en arrière. */
	public function testWhatIsDoneStays(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivationStarted = $this->createShiftable([
			[ACTION_SEMIS_PEPINIERE, TRUE, 12], [ACTION_PLANTATION, TRUE, 18], [ACTION_FERTILISATION, FALSE, 22], [ACTION_FERTILISATION, FALSE, NULL]
		], [27, 29]);
		$eCultivationNew = $this->createShiftable([[ACTION_PLANTATION, FALSE, 23]], [30, 31]);

		$getExpected = fn(int $increment): array => [
			[
				[$this->week(12), $this->week(18)],
				[$this->week(22 + $increment), NULL],
				[$this->week(27 + $increment), $this->week(28 + $increment), $this->week(29 + $increment)]
			],
			[
				[],
				[$this->week(23 + $increment)],
				[$this->week(30 + $increment), $this->week(31 + $increment)]
			]
		];

		$position = 0;

		foreach([3, -5] as $increment) {

			$thrown = $this->shift([$eCultivationStarted, $eCultivationNew], $increment);
			$position += $increment;

			$this->assertTrue($thrown instanceof \ReloadAction, 'le décalage de '.$increment.' semaines est refusé : '.$this->describeThrown($thrown));
			$this->assertEquals($getExpected($position), array_map($this->getWeeks(...), [$eCultivationStarted, $eCultivationNew]), 'après un décalage de '.$increment.' semaines');

		}

	}

	/** Le ruban se saisit tant qu'un geste y déplacerait quelque chose. */
	public function testWhatCanBeShifted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$done = [[ACTION_SEMIS_PEPINIERE, TRUE, 12], [ACTION_PLANTATION, TRUE, 16]];
		$todo = [ACTION_FERTILISATION, FALSE, 22];

		$cases = [
			'rien de fait' => [TRUE, $this->createShiftable([[ACTION_SEMIS_PEPINIERE, FALSE, 22], [ACTION_PLANTATION, FALSE, 26]])],
			'plantée, une intervention à faire' => [TRUE, $this->createShiftable([...$done, $todo])],
			'tout est fait, la récolte est attendue' => [TRUE, $this->createShiftable($done, [27, 29])],
			'tout est fait, rien n\'est attendu' => [FALSE, $this->createShiftable($done)],
			'tout est fait, une intervention n\'a pas de semaine' => [FALSE, $this->createShiftable([...$done, [ACTION_FERTILISATION, FALSE, NULL]])],
			'tout est fait, la récolte a commencé' => [FALSE, $this->createShiftable($done, [18, 24])],
			'clôturée avec une intervention à faire' => [FALSE, $this->createShiftable([...$done, $todo])]
		];

		$this->createHarvest($this->createTaskHarvest($cases['tout est fait, la récolte a commencé'][1], $this->week(19)), 4, week_date_starts($this->week(19)));
		$this->closeSeries(SeriesLib::getById($cases['clôturée avec une intervention à faire'][1]['series']['id']));

		foreach($cases as $case => [$expected, $eCultivation]) {
			$this->assertEquals($expected, $this->getBar($this->getTrack($eCultivation))->classList->contains('series-item-timeline-event-shiftable'), $case);
		}

	}

	/**
	 * Pendant le geste, chaque bord du ruban va où le met le plan de culture une fois la série décalée
	 * (`Series.getShiftEdges()`) : le bord que tient une intervention faite ne bouge que si ce qui se décale passe devant.
	 */
	public function testTheEdgesFollowTheGesture(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$sown = [[ACTION_SEMIS_PEPINIERE, TRUE, 12], [ACTION_PLANTATION, FALSE, 20]];

		foreach([
			'rien de fait' => [[[ACTION_SEMIS_PEPINIERE, FALSE, 22], [ACTION_PLANTATION, FALSE, 26]], [30, 32], FALSE],
			'semée, la récolte attendue' => [$sown, [27, 29], FALSE],
			'semée, sans récolte attendue' => [$sown, [], FALSE],
			'faite après ce qui reste' => [[[ACTION_SEMIS_PEPINIERE, FALSE, 16], [ACTION_PLANTATION, TRUE, 19]], [], FALSE],
			'tout est fait, la récolte attendue' => [[[ACTION_SEMIS_PEPINIERE, TRUE, 12], [ACTION_PLANTATION, TRUE, 19]], [27, 29], FALSE],
			'pérenne, dont le ruban va au-delà des interventions' => [$sown, [27, 29], TRUE]
		] as $case => [$tasks, $harvest, $perennial]) {

			$eCultivation = $this->createShiftable($tasks, $harvest, $perennial);

			foreach([4, -3, -10] as $increment) {

				$track = $this->getTrack($eCultivation);
				$bar = $this->getBar($track);

				$edges = $this->playScreen(['crop/series/static/js/series.js'], ['plan' => $track->ownerDocument->saveHtml($track)], [], '
					open(screens.plan);
					return run(get(".series-item-planning-timeline"), `
						const moving = [...this.querySelectorAll(".series-item-timeline-event-movable"), ...this.querySelectorAll(".series-item-timeline-event-period")];
						return Series.getShiftEdges(this.qs(".series-item-timeline-event-full"), this, moving)('.$increment.');
					`);
				');

				$thrown = $this->shift([$eCultivation], $increment);
				$this->assertTrue($thrown instanceof \ReloadAction, $case.' : le décalage de '.$increment.' semaines est refusé : '.$this->describeThrown($thrown));

				$barShifted = $this->getBar($this->getTrack($eCultivation));
				$getWeeks = fn(string $edge): int => (int)round(((int)$barShifted->getAttribute($edge) - (int)$bar->getAttribute($edge)) / (7 * 86400));

				$this->assertEquals([$getWeeks('data-first'), $getWeeks('data-last')], $edges, $case.', '.$increment.' semaines');

			}

		}

	}

}
?>

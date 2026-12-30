<?php
namespace series;

/**
 * Le nombre et le retrait du matériel suivent l'intervention qui se recopie de l'itinéraire à la série par l'API, de la
 * répétition à ses occurrences, d'une série ou d'un itinéraire à sa copie, et de la série à l'itinéraire, où une
 * répétition devient autant d'interventions qui laissent le même matériel en place.
 *
 * La série créée depuis l'écran, où une tuile remplace le matériel de l'implantation, est dans `SeriesFrise`. La copie
 * d'une structure entière, qui change les identifiants, est dans `structure\School`.
 *
 * Lancement : dev/test package=series file=TaskToolsCopy
 */
class TaskToolsCopyTest extends TaskToolsFixtureTest {

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION));
	}

	/** Les interventions d'une série dans l'ordre du calendrier, chacune avec ce que porte la base. */
	private function readSeries(Series $eSeries): array {

		$tasks = Task::model()
			->select(['id', 'plannedWeek'])
			->whereSeries($eSeries)
			->sort(['plannedWeek' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Task $eTask) => $eTask);

		return array_map($this->readUses(...), $tasks);

	}

	private function readSequence(\sequence\Sequence $eSequence): array {

		$flows = \sequence\Flow::model()
			->select(['id'])
			->whereSequence($eSequence)
			->sort(['weekOnly' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\sequence\Flow $eFlow) => $eFlow);

		return array_map($this->readUses(...), $flows);

	}

	/**
	 * L'itinéraire plante et pose 40 arceaux en semaine 18, pose deux filets chaque semaine de la 20 à la 22 et retire 25
	 * arceaux en semaine 30. La série créée porte tout, occurrences et répétition comprises, et les filets n'y sont en
	 * place qu'une fois.
	 */
	public function testSequenceToSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];
		$net = $this->createTool()['id'];

		$eSequence = $this->createSequence(1, 'Itinéraire avec matériel '.uniqid());
		$eCrop = $this->getCrops($eSequence)->first();

		$this->setUses($this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 18), [$hoop => 40]);
		$this->setUses($this->createFlow($eSequence, $eCrop, ACTION_FERTILISATION, 30), [], [$hoop => 25]);

		$eFlowRepeat = $this->createFlow($eSequence, $eCrop, ACTION_FERTILISATION, 20);
		$this->setUses($eFlowRepeat, [$net => 2]);

		// En direct : le décor ne pose qu'une intervention ponctuelle, sans la passer en répétition
		\sequence\Flow::model()->update($eFlowRepeat, [
			'weekOnly' => NULL, 'yearOnly' => NULL,
			'weekStart' => 20, 'yearStart' => 0, 'weekStop' => 22, 'yearStop' => 0,
			'frequency' => \sequence\Flow::W1,
		]);

		$create = $this->callApi('POST', 'series', body: ['season' => $this->getSeason(), 'sequence' => $eSequence['id'], 'lengthTarget' => 25]);

		if($this->assertEquals(201, $create['status'], json_encode($create['body'])) === FALSE) {
			return;
		}

		$eSeries = SeriesLib::getById($create['body']['id']);

		$laid = [[$hoop], [$hoop => 40], NULL];
		$repeated = [[$net], [$net => 2], NULL];
		$removed = [[$hoop], [$hoop => 25], [$hoop]];

		$this->assertEquals([$laid, $repeated, $repeated, $repeated, $removed], $this->readSeries($eSeries), 'chaque intervention de la série');

		$eRepeat = Task::model()->select(['repeat'])->whereSeries($eSeries)->whereRepeat('!=', NULL)->get()['repeat'];
		$this->assertEquals($repeated, $this->readUses($eRepeat), 'la répétition');

		$this->forgetTools();

		$inPlace = \work\ToolLib::getInPlace($this->eStructure, TaskLib::getBySeries($eSeries));

		$this->assertEquals([$hoop => 15, $net => 2], array_last($inPlace), 'les deux filets de la répétition comptent une fois');

	}

	/** Une occurrence née à l'ouverture de sa semaine porte ce que dit la répétition. */
	public function testRepeatToOccurrence(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$net = $this->createTool()['id'];
		$week = \Clock::week();
		$weekNext = toWeek(strtotime($week.' + 1 WEEK'));

		$eTask = new Task([
			'structure' => $this->eStructure,
			'season' => $this->getSeason(),
			'series' => new Series(),
			'cultivation' => new Cultivation(),
			'plant' => $this->getPlant(),
			'variety' => new \plant\Variety(),
			'action' => $this->getAction(ACTION_FERTILISATION),
			'category' => $this->getCategoryCulture(),
			'methods' => [],
			'tools' => [$net],
			'toolsQuantity' => [$net => 2],
			'toolsRemoved' => NULL,
			'products' => [],
			'description' => NULL,
			'timeExpected' => NULL,
			'harvestSize' => new \plant\Size(),
			'fertilizer' => NULL,
			'status' => Task::TODO,
			'plannedWeek' => $week,
			'plannedDate' => NULL,
			'repeatMaster' => new Repeat(['frequency' => Repeat::W1, 'stop' => NULL])
		]);

		TaskLib::create($eTask);

		$eRepeat = Task::model()->select(['repeat'])->whereId($eTask)->get()['repeat'];

		RepeatLib::createForWeek($this->eStructure, $weekNext);

		$eTaskNext = Task::model()
			->select(['id'])
			->whereRepeat($eRepeat)
			->wherePlannedWeek($weekNext)
			->get();

		if($this->assertTrue($eTaskNext->notEmpty(), 'l\'occurrence de la semaine suivante est créée') === FALSE) {
			return;
		}

		$this->assertEquals([[$net], [$net => 2], NULL], $this->readUses($eTaskNext));

	}

	public function testSeriesDuplicated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];

		$eSeries = $this->createSeries('Série à dupliquer');
		$eCultivation = $this->createCultivation($eSeries);

		$this->setUses($this->createTask($eCultivation, ACTION_PLANTATION, week: $this->getSeason().'-W12'), [$hoop => 40]);
		$this->setUses($this->createTask($eCultivation, ACTION_FERTILISATION, week: $this->getSeason().'-W19'), [], [$hoop => 25]);

		$cSeriesNew = SeriesLib::duplicateCollection(
			Series::model()->select(Series::getSelection())->whereId($eSeries)->getCollection(),
			$eSeries['season'],
			new \Collection([$this->getAction(ACTION_FERTILISATION)]),
			1,
			[
				'name' => [$eSeries['id'] => ['Copie du décor']],
				'taskInterval' => [$eSeries['id'] => [0]],
			],
			FALSE
		);

		if($this->assertEquals(1, $cSeriesNew->count(), 'la duplication rend sa copie') === FALSE) {
			return;
		}

		$this->assertEquals([
			[[$hoop], [$hoop => 40], NULL],
			[[$hoop], [$hoop => 25], [$hoop]],
		], $this->readSeries($cSeriesNew->first()));

	}

	public function testSequenceDuplicated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		$this->setUses($this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 18), [$hoop => 40]);
		$this->setUses($this->createFlow($eSequence, $eCrop, ACTION_FERTILISATION, 30), [], [$hoop => 25]);

		$fw = new \FailWatch();

		$cSequenceNew = \sequence\SequenceLib::duplicate(
			\sequence\SequenceLib::getById($eSequence['id']),
			[$this->getAction(ACTION_FERTILISATION)['id']],
			['name' => ['Copie du décor'], 'shift' => ['0']]
		);

		if($this->assertTrue($fw->ok() and $cSequenceNew->count() === 1, 'la duplication rend sa copie') === FALSE) {
			return;
		}

		$this->assertEquals([
			[[$hoop], [$hoop => 40], NULL],
			[[$hoop], [$hoop => 25], [$hoop]],
		], $this->readSequence($cSequenceNew->first()));

	}

	/**
	 * Une répétition de la série devient autant d'interventions de l'itinéraire. Chacune ne garde que ce qu'elle ajoute à
	 * ce que la répétition a déjà posé ou retiré, et cite sans nombre le matériel posé déjà compté.
	 */
	public function testSeriesToSequence(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];
		$net = $this->createTool()['id'];
		$tarp = $this->createTool()['id'];
		$season = $this->getSeason();

		$eCultivation = $this->getCultivation();

		$this->setUses($this->createTask($eCultivation, ACTION_PLANTATION, week: $season.'-W12'), [$hoop => 40]);

		$eTaskFirst = $this->createTask($eCultivation, ACTION_FERTILISATION, week: $season.'-W14');
		$eTaskSecond = $this->createTask($eCultivation, ACTION_FERTILISATION, week: $season.'-W15');
		$eTaskThird = $this->createTask($eCultivation, ACTION_FERTILISATION, week: $season.'-W16');
		$eTaskAlone = $this->createTask($eCultivation, ACTION_FERTILISATION, week: $season.'-W17');

		$this->setUses($eTaskFirst, [$net => NULL], [$hoop => 5]);
		$this->setUses($eTaskSecond, [$net => 2, $tarp => 3], [$hoop => 7]);
		$this->setUses($eTaskThird, [$net => 2, $tarp => 3], [$hoop => 7]);
		$this->setUses($eTaskAlone, [$net => 2], [$hoop => 5]);

		$this->setRepeat($eTaskFirst, $eTaskSecond, $eTaskThird);

		$eSequence = new \sequence\Sequence(['name' => 'Itinéraire du décor']);

		$fw = new \FailWatch();

		\sequence\SequenceLib::createFromSeries(
			$eSequence,
			SeriesLib::getById($this->getSeries()['id']),
			new \Collection([$this->getAction(ACTION_FERTILISATION)])
		);

		if($this->assertTrue($fw->ok(), 'l\'itinéraire se crée') === FALSE) {
			return;
		}

		$this->assertEquals([
			[[$hoop], [$hoop => 40], NULL],
			[[$hoop, $net], [$hoop => 5], [$hoop]],
			[[$hoop, $net, $tarp], [$hoop => 2, $net => 2, $tarp => 3], [$hoop]],
			[[$net, $tarp], NULL, NULL],
			[[$hoop, $net], [$hoop => 5, $net => 2], [$hoop]],
		], $this->readSequence($eSequence), 'chaque occurrence garde ce qu\'elle ajoute, l\'intervention seule garde tout');

	}

	/**
	 * L'itinéraire tiré d'une série laisse en place le même matériel qu'elle après chaque intervention, quand un retrait
	 * total rencontre une répétition.
	 */
	public function testSeriesToSequenceLeavesTheSameInPlace(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// `[semaine, nombre, retiré, répétition]` pour chaque intervention, puis l'état attendu après chacune, FALSE quand plus rien n'est en place
		$cases = [
			'un retrait répété, tout puis cinq' => [[[10, 40, FALSE, 0], [11, NULL, TRUE, 8], [12, 5, TRUE, 8]], [40, FALSE, FALSE]],
			'un retrait répété, cinq puis tout' => [[[10, 40, FALSE, 0], [11, 5, TRUE, 8], [12, NULL, TRUE, 8]], [40, 35, FALSE]],
			'une pose répétée reprend après le retrait' => [[[10, 2, FALSE, 9], [11, 2, FALSE, 9], [12, NULL, TRUE, 0], [13, 2, FALSE, 9], [14, 2, FALSE, 9]], [2, 2, FALSE, 2, 2]],
			'une pose et un retrait répétés, en alternance' => [[[10, 2, FALSE, 9], [11, NULL, TRUE, 8], [12, 2, FALSE, 9], [13, NULL, TRUE, 8]], [2, FALSE, 2, FALSE]],
			'la dernière occurrence la semaine du retrait' => [[[10, 2, FALSE, 9], [11, NULL, TRUE, 0], [11, 2, FALSE, 9]], [2, FALSE, FALSE]],
		];

		$tool = $this->createTool()['id'];
		$season = $this->getSeason();

		foreach($cases as $case => [$rows, $expected]) {

			$eSeries = $this->createSeries('Série du décor '.uniqid());
			$eCultivation = $this->createCultivation($eSeries);
			$repeats = [];

			foreach($rows as [$week, $quantity, $removed, $repeat]) {

				$eTask = $this->createTask($eCultivation, ACTION_FERTILISATION, week: $season.'-W'.$week);
				$this->setUses($eTask, $removed ? [] : [$tool => $quantity], $removed ? [$tool => $quantity] : []);

				if($repeat !== 0) {
					$repeats[$repeat][] = $eTask;
				}

			}

			foreach($repeats as $tasks) {
				$this->setRepeat(...$tasks);
			}

			$eSequence = new \sequence\Sequence(['name' => 'Itinéraire du décor '.uniqid()]);
			$fw = new \FailWatch();

			\sequence\SequenceLib::createFromSeries($eSequence, SeriesLib::getById($eSeries['id']), new \Collection([$this->getAction(ACTION_FERTILISATION)]));

			if($this->assertTrue($fw->ok(), $case.', l\'itinéraire se crée : '.$fw) === FALSE) {
				continue;
			}

			$this->forgetTools();

			$getStates = fn(\Collection $c): array => array_values(array_map(
				fn(array $inPlace) => array_key_exists($tool, $inPlace) ? $inPlace[$tool] : FALSE,
				\work\ToolLib::getInPlace($this->eStructure, $c)
			));

			$this->assertEquals($expected, $getStates(TaskLib::getBySeries($eSeries)), $case.', dans la série');
			$this->assertEquals($expected, $getStates(\sequence\FlowLib::getBySequence($eSequence)), $case.', dans l\'itinéraire');

		}

	}

}
?>

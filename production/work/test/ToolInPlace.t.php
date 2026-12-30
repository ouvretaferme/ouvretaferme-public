<?php
namespace work;

/**
 * Le matériel en place après chaque intervention d'une série (`ToolLib::getInPlace()`) : les poses s'additionnent, un
 * retrait ôte son nombre ou tout, et une répétition compte une seule fois (décidé le 2026-12-22).
 *
 * Chaque cas donne ses interventions dans l'ordre du calendrier et lit l'état après chacune, `[matériel => nombre]`. Un
 * matériel absent n'est plus en place, NULL dit qu'il l'est sans qu'on sache combien. Quatre cas partent des lectures
 * qui alimentent les écrans, celle d'une série et celle d'un itinéraire, annuel puis pérenne.
 *
 * Les derniers cas lisent ce que chaque écran dit d'un retrait (`ToolLib::fillRemovals()`) : le nombre retiré et ce qui
 * reste sur l'intervention qui retire, les semaines de départ sur celle qui pose.
 *
 * Lancement : dev/test package=work file=ToolInPlace
 */
class ToolInPlaceTest extends \series\TaskToolsFixtureTest {

	/** Le matériel du cas, `[nom => id]`. */
	private array $ids;

	public function setUp(): void {

		parent::setUp();

		$this->ids = [
			'arceau' => $this->createTool()['id'],
			'filet' => $this->createTool()['id'],
			'plateau' => $this->createTool('tray')['id'],
			'produit' => $this->createTool('phyto')['id'],
		];

	}

	/** Une intervention qui pose `$laid` et retire `$removed`, `[nom => nombre]`. */
	private function getTaskWith(array $laid = [], array $removed = [], int $repeat = 0, int $series = 1, ?string $plannedWeek = '2026-W10', ?string $doneWeek = NULL): \series\Task {

		$toIds = fn(array $quantities): array => array_combine(array_map(fn(string $name): int => $this->ids[$name], array_keys($quantities)), $quantities);

		$quantities = array_filter($toIds($laid + $removed), fn(?int $quantity) => $quantity !== NULL);

		return new \series\Task([
			'series' => ($series === 0) ? new \series\Series() : new \series\Series(['id' => $series]),
			'repeat' => ($repeat === 0) ? new \series\Repeat() : new \series\Repeat(['id' => $repeat]),
			'plannedWeek' => $plannedWeek,
			'doneWeek' => $doneWeek,
			'tools' => array_keys($toIds($laid + $removed)),
			'toolsQuantity' => ($quantities === []) ? NULL : $quantities,
			'toolsRemoved' => ($removed === []) ? NULL : array_keys($toIds($removed)),
		]);

	}

	/** L'état après chaque intervention, au rang de chacune, NULL pour celle qui n'a pas de place dans le calendrier. */
	private function getStates(\series\Task ...$tasks): array {

		foreach($tasks as $index => $eTask) {
			$eTask['id'] = $index + 1;
		}

		$inPlace = ToolLib::getInPlace($this->eStructure, new \Collection($tasks));

		return array_map(fn(\series\Task $eTask): ?array => $this->getNamed($inPlace[$eTask['id']] ?? NULL), $tasks);

	}

	private function getNamed(?array $quantities): ?array {

		if($quantities === NULL) {
			return NULL;
		}

		$names = array_flip($this->ids);

		return array_combine(array_map(fn(int $id): string => $names[$id] ?? 'inconnu', array_keys($quantities)), $quantities);

	}

	public function testLaidThenRemoved(): void {

		$this->assertEquals([['arceau' => 40], ['arceau' => 15], []], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 25]),
			$this->getTaskWith(removed: ['arceau' => NULL])
		), 'un retrait de 25 en laisse 15, un retrait sans nombre retire tout');

		$this->assertEquals([['arceau' => 40], []], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 60])
		), 'on ne retire pas plus que ce qui est en place');

		$this->assertEquals([['arceau' => 40], []], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 40])
		), 'retirer le compte exact retire tout');

		$this->assertEquals([['arceau' => 40], ['arceau' => 50]], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(['arceau' => 10])
		), 'deux poses s\'additionnent');

	}

	public function testRemovingLeavesTheOthers(): void {

		$this->assertEquals([['arceau' => 40, 'filet' => 2], ['filet' => 2], ['filet' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 40, 'filet' => 2]),
			$this->getTaskWith(removed: ['arceau' => NULL]),
			$this->getTaskWith(removed: ['arceau' => 5])
		), 'le filet reste, et retirer ce qui n\'est plus là ne change rien');

		$this->assertEquals([['arceau' => 40], ['filet' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(['filet' => 2], removed: ['arceau' => NULL])
		), 'une même intervention pose l\'un et retire l\'autre');

	}

	/**
	 * Un matériel posé sans nombre est en place sans qu'on sache combien, et 0, « déjà compté ailleurs », est un nombre.
	 */
	public function testNoQuantityIsNotZero(): void {

		$this->assertEquals([['arceau' => NULL], ['arceau' => NULL], []], $this->getStates(
			$this->getTaskWith(['arceau' => NULL]),
			$this->getTaskWith(removed: ['arceau' => 5]),
			$this->getTaskWith(removed: ['arceau' => NULL])
		), 'un retrait partiel d\'un nombre inconnu le laisse inconnu');

		$this->assertEquals([['arceau' => 40], ['arceau' => 40]], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(['arceau' => NULL])
		), 'citer le matériel sans nombre n\'ajoute rien à un nombre connu');

		$this->assertEquals([['arceau' => NULL], ['arceau' => 10]], $this->getStates(
			$this->getTaskWith(['arceau' => NULL]),
			$this->getTaskWith(['arceau' => 10])
		), 'le premier nombre saisi se compte');

		$this->assertEquals([['arceau' => 0], ['arceau' => 0], []], $this->getStates(
			$this->getTaskWith(['arceau' => 0]),
			$this->getTaskWith(['arceau' => NULL]),
			$this->getTaskWith(removed: ['arceau' => NULL])
		), '0 est en place jusqu\'à son retrait');

	}

	public function testRepeatCountsOnce(): void {

		$this->assertEquals([['arceau' => 2], ['arceau' => 2], ['arceau' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(['arceau' => 2], repeat: 9)
		), 'une pose répétée trois semaines compte une fois');

		$this->assertEquals([['arceau' => 2], ['arceau' => 4]], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(['arceau' => 2], repeat: 10)
		), 'deux répétitions sont deux poses');

		$this->assertEquals([['arceau' => 2], ['arceau' => 5], ['arceau' => 5], ['arceau' => 5]], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(['arceau' => 5], repeat: 9),
			$this->getTaskWith(['arceau' => 3], repeat: 9),
			$this->getTaskWith(['arceau' => 5], repeat: 9)
		), 'le plus grand nombre dit par la répétition est celui qui compte');

		$this->assertEquals([['arceau' => 40], ['arceau' => 15], ['arceau' => 15]], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 9),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 9)
		), 'un retrait répété compte une fois lui aussi');

		$this->assertEquals([['arceau' => 2], [], ['arceau' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W11'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W12')
		), 'une fois tout retiré, la répétition repose le matériel la semaine suivante');

	}

	/** L'ordre de deux interventions d'une même semaine n'est pas toujours choisi : l'occurrence peut se lire après le retrait. */
	public function testRepeatInTheWeekOfTheRemoval(): void {

		foreach([2, NULL] as $quantity) {

			$this->assertEquals([['arceau' => $quantity], [], [], ['arceau' => $quantity]], $this->getStates(
				$this->getTaskWith(['arceau' => $quantity], repeat: 9),
				$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W11'),
				$this->getTaskWith(['arceau' => $quantity], repeat: 9, plannedWeek: '2026-W11'),
				$this->getTaskWith(['arceau' => $quantity], repeat: 9, plannedWeek: '2026-W12')
			), 'l\'occurrence de la semaine du retrait ne repose rien, la suivante repose');

		}

		$this->assertEquals([['arceau' => 2], [], [], [], []], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(removed: ['arceau' => NULL], repeat: 10, plannedWeek: '2026-W11'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W11'),
			$this->getTaskWith(removed: ['arceau' => NULL], repeat: 10, plannedWeek: '2026-W12'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W12')
		), 'un retrait total qui se répète tient chaque semaine');

		$this->assertEquals([['arceau' => 2], [], [], [], ['arceau' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 2], repeat: 9),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W11'),
			$this->getTaskWith(removed: ['arceau' => 1], plannedWeek: '2026-W12'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W12'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W13')
		), 'un retrait qui ne trouve rien en place vaut pour toute sa semaine');

		$this->assertEquals([['arceau' => 40], [], ['arceau' => 2]], $this->getStates(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W11'),
			$this->getTaskWith(['arceau' => 2], repeat: 9, plannedWeek: '2026-W11')
		), 'une répétition qui commence cette semaine-là pose son matériel');

	}

	public function testEachSeriesIsCountedApart(): void {

		$this->assertEquals([['arceau' => 40], ['arceau' => 10], [], ['arceau' => 10]], $this->getStates(
			$this->getTaskWith(['arceau' => 40], series: 1),
			$this->getTaskWith(['arceau' => 10], series: 2),
			$this->getTaskWith(removed: ['arceau' => NULL], series: 1),
			$this->getTaskWith(series: 2)
		), 'retirer dans une série ne touche pas l\'autre');

	}

	/**
	 * Ce qui n'a pas de place dans le calendrier d'une série ne compte pas : l'arceau du témoin n'y ajoute rien.
	 */
	public function testOutOfTheCalendar(): void {

		$this->assertEquals([NULL, NULL, ['arceau' => 1], ['arceau' => 3]], $this->getStates(
			$this->getTaskWith(['arceau' => 5], plannedWeek: NULL),
			$this->getTaskWith(['arceau' => 7], series: 0),
			$this->getTaskWith(['arceau' => 1]),
			$this->getTaskWith(['arceau' => 2], plannedWeek: NULL, doneWeek: '2026-W11')
		), 'sans semaine ou hors série, l\'intervention ne compte pas ; faite sans avoir été prévue, elle compte');

	}

	public function testOnlyWhatCanBeRemoved(): void {

		$this->assertEquals([['arceau' => 1]], $this->getStates(
			$this->getTaskWith(['plateau' => 3, 'produit' => 1, 'arceau' => 1])
		), 'ni un plateau ni un produit ne reste en place');

		$this->ids['effacé'] = PHP_INT_MAX;

		$this->assertEquals([['arceau' => 1]], $this->getStates(
			$this->getTaskWith(['effacé' => 4, 'arceau' => 1])
		), 'un matériel que la structure n\'a plus ne compte pas');

	}

	/**
	 * La lecture de la série porte tout ce que le calcul demande, et rend les interventions dans l'ordre du calendrier,
	 * semaine de réalisation comprise.
	 */
	public function testFromTheSeries(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$season = $this->getSeason();

		// Créées dans le désordre : le retrait d'abord
		$eTaskRemoved = $this->createTask(week: $season.'-W19');
		$this->setUses($eTaskRemoved, [], [$this->ids['arceau'] => 25]);

		$eTaskLaid = $this->createTask(week: $season.'-W12');
		$this->setUses($eTaskLaid, [$this->ids['arceau'] => 40]);

		$eTaskDone = $this->createTask(status: \series\Task::DONE, week: $season.'-W15');
		$this->setUses($eTaskDone, [$this->ids['arceau'] => 10]);

		$cTask = \series\TaskLib::getBySeries($this->getSeries());
		$inPlace = array_map($this->getNamed(...), ToolLib::getInPlace($this->eStructure, $cTask));

		$this->assertEquals([
			$eTaskLaid['id'] => ['arceau' => 40],
			$eTaskDone['id'] => ['arceau' => 50],
			$eTaskRemoved['id'] => ['arceau' => 25],
		], $inPlace);

		$this->assertEquals(
			[$this->ids['arceau'] => ['quantity' => 25, 'removed' => TRUE]],
			$cTask->find(fn(\series\Task $eTask) => $eTask->is($eTaskRemoved), limit: 1)['toolsUses'],
			'la série rend aussi ce que chaque intervention pose et retire'
		);

	}

	public function testFromTheSequence(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$eFlowRemoved = $this->createFlow($eSequence, $eCrop, weekOnly: 30);
		$this->setUses($eFlowRemoved, [], [$this->ids['arceau'] => 25]);

		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 20);
		$this->setUses($eFlowLaid, [$this->ids['arceau'] => 40]);

		$inPlace = ToolLib::getInPlace($this->eStructure, \sequence\FlowLib::getBySequence($eSequence));

		$this->assertEquals([['arceau' => 40], ['arceau' => 15]], [
			$this->getNamed($inPlace[$eFlowLaid['id']]),
			$this->getNamed($inPlace[$eFlowRemoved['id']])
		]);

	}

	/**
	 * Dans une semaine, l'itinéraire se compte dans l'ordre choisi à l'écran : une intervention sans position passe après les
	 * autres, et une intervention étalée suit la position de sa première semaine.
	 */
	public function testFromTheSequenceInTheChosenOrder(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		$this->setUses($this->createFlow($eSequence, $eCrop, weekOnly: 10), [$this->ids['arceau'] => 40]);

		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 20);
		$this->setUses($eFlowLaid, [$this->ids['arceau'] => 30]);

		$eFlowRemoved = $this->createFlow($eSequence, $eCrop, weekOnly: 20);
		$this->setUses($eFlowRemoved, [], [$this->ids['arceau'] => NULL]);

		\sequence\FlowLib::updatePosition($eSequence, [[$eFlowRemoved['id'], 'only'], [$eFlowLaid['id'], 'only']]);

		$eFlowUnplaced = $this->createFlow($eSequence, $eCrop, weekOnly: 21);
		$this->setUses($eFlowUnplaced, [$this->ids['arceau'] => 10]);

		$eFlowPlaced = $this->createFlow($eSequence, $eCrop, weekOnly: 21);
		$this->setUses($eFlowPlaced, [], [$this->ids['arceau'] => NULL]);

		\sequence\FlowLib::updatePosition($eSequence, [[$eFlowPlaced['id'], 'only']]);

		$eFlowAfter = $this->createFlow($eSequence, $eCrop, weekOnly: 22);
		$this->setUses($eFlowAfter, [$this->ids['arceau'] => 20]);

		$eFlowSpread = $this->createFlow($eSequence, $eCrop, weekOnly: 22);
		$this->setUses($eFlowSpread, [], [$this->ids['arceau'] => NULL]);

		// En direct : le décor ne pose qu'une intervention d'une semaine
		\sequence\Flow::model()->update($eFlowSpread, [
			'weekOnly' => NULL, 'yearOnly' => NULL,
			'weekStart' => 22, 'yearStart' => 0, 'weekStop' => 24, 'yearStop' => 0,
			'frequency' => \sequence\Flow::W1
		]);

		\sequence\FlowLib::updatePosition($eSequence, [[$eFlowSpread['id'], 'start'], [$eFlowAfter['id'], 'only']]);

		$inPlace = ToolLib::getInPlace($this->eStructure, \sequence\FlowLib::getBySequence($eSequence));

		$this->assertEquals([[], ['arceau' => 30]], [
			$this->getNamed($inPlace[$eFlowRemoved['id']]),
			$this->getNamed($inPlace[$eFlowLaid['id']])
		], 'tout est retiré, puis 30 sont posés');

		$this->assertEquals([[], ['arceau' => 10]], [
			$this->getNamed($inPlace[$eFlowPlaced['id']]),
			$this->getNamed($inPlace[$eFlowUnplaced['id']])
		], 'la pose sans position passe après le retrait qui en a une');

		$this->assertEquals([[], ['arceau' => 20]], [
			$this->getNamed($inPlace[$eFlowSpread['id']]),
			$this->getNamed($inPlace[$eFlowAfter['id']])
		], 'le retrait étalé suit la position de sa première semaine, avant la pose');

	}

	/** Une pérenne se compte dans l'ordre de ses saisons puis de ses semaines, pas dans celui où ses interventions sont créées. */
	public function testFromAPerennialSequence(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		\sequence\Sequence::model()->update($eSequence, ['cycle' => \sequence\Sequence::PERENNIAL, 'perennialLifetime' => 3]);

		$eFlowCleared = $this->createFlow($eSequence, $eCrop, weekOnly: 10);
		$this->setUses($eFlowCleared, [], [$this->ids['arceau'] => NULL]);

		$eFlowRemoved = $this->createFlow($eSequence, $eCrop, weekOnly: 40);
		$this->setUses($eFlowRemoved, [], [$this->ids['arceau'] => 25]);

		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 20);
		$this->setUses($eFlowLaid, [$this->ids['arceau'] => 40]);

		// En direct : le décor ne pose qu'une intervention d'itinéraire annuel
		\sequence\Flow::model()->update($eFlowCleared, ['yearOnly' => NULL, 'seasonOnly' => 2]);
		\sequence\Flow::model()->whereId('IN', [$eFlowRemoved['id'], $eFlowLaid['id']])->update(['yearOnly' => NULL, 'seasonOnly' => 1]);

		$inPlace = ToolLib::getInPlace($this->eStructure, \sequence\FlowLib::getBySequence($eSequence));

		$this->assertEquals([['arceau' => 40], ['arceau' => 15], []], [
			$this->getNamed($inPlace[$eFlowLaid['id']]),
			$this->getNamed($inPlace[$eFlowRemoved['id']]),
			$this->getNamed($inPlace[$eFlowCleared['id']])
		], 'posé en saison 1, retiré en partie, puis tout retiré en saison 2');

		$this->assertEquals('retrait de 25 en s40, de 15 en s10, saison 2', $this->getFlowDepartures($eSequence, $eFlowLaid));

	}

	/** Un itinéraire annuel commence l'année d'avant et finit celle d'après : le retrait dit la sienne quand elle change. */
	public function testFromTheYearsOfASequence(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 45);
		$this->setUses($eFlowLaid, [$this->ids['arceau'] => 40]);

		$removals = array_map(function(array $removal) use($eSequence, $eCrop): \sequence\Flow {

			[$week, $quantity] = $removal;

			$eFlow = $this->createFlow($eSequence, $eCrop, weekOnly: $week);
			$this->setUses($eFlow, [], [$this->ids['arceau'] => $quantity]);

			return $eFlow;

		}, [[50, 5], [10, 10], [5, NULL]]);

		$place = function(int $yearLaid, int ...$years) use($eFlowLaid, $removals): void {

			// En direct : le décor pose toute intervention l'année de l'itinéraire
			foreach([$eFlowLaid, ...$removals] as $position => $eFlow) {
				\sequence\Flow::model()->update($eFlow, ['yearOnly' => [$yearLaid, ...$years][$position]]);
			}

		};

		$place(-1, -1, 0, 1);
		$this->assertEquals('retrait de 5 en s50, de 10 en s10, n, de 25 en s5, n+1', $this->getFlowDepartures($eSequence, $eFlowLaid), 'posé l\'année d\'avant');

		$place(0, 0, 1, 1);
		$this->assertEquals('retrait de 5 en s50, de 35 en s5, n+1', $this->getFlowDepartures($eSequence, $eFlowLaid), 'posé l\'année de l\'itinéraire, et tout parti avant le retrait de 10');

	}

	private function getFlowDepartures(\sequence\Sequence $eSequence, \sequence\Flow $eFlowLaid): string {

		$cFlow = \sequence\FlowLib::getBySequence($eSequence);
		ToolLib::fillRemovals($this->eStructure, $cFlow);

		return $this->getDeparturesText($cFlow->find(fn(\sequence\Flow $eFlow) => $eFlow->is($eFlowLaid))->first());

	}

	/**
	 * Par intervention, à son rang : ce qu'elle retire, `[matériel => [nombre, reste]]`, puis ce qui retire ce qu'elle pose,
	 * `[matériel => [[semaine, nombre, reste, partagé]]]`.
	 */
	private function getRemovals(\series\Task ...$tasks): array {

		foreach($tasks as $index => $eTask) {
			$eTask['id'] = $index + 1;
		}

		ToolLib::fillRemovals($this->eStructure, new \Collection($tasks));

		return array_map(fn(\series\Task $eTask): array => [
			$this->getNamed(array_map(fn(array $taken) => [$taken['quantity'], $taken['left']], $eTask['toolsTaken'])),
			$this->getNamed(array_map(
				fn(array $departures) => array_map(fn(array $departure) => [$departure['week'], $departure['quantity'], $departure['left'], $departure['shared']], $departures),
				$eTask['toolsDepartures']
			))
		], $tasks);

	}

	public function testRemovalsOfOneLaying(): void {

		$this->assertEquals([
			[[], ['arceau' => [[12, 25, 15, FALSE], [14, 15, 0, FALSE]], 'filet' => [[14, 2, 0, FALSE]]]],
			[['arceau' => [25, 15]], []],
			[['arceau' => [15, 0], 'filet' => [2, 0]], []],
			[['arceau' => [NULL, 0]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40, 'filet' => 2]),
			$this->getTaskWith(removed: ['arceau' => 25], plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => NULL, 'filet' => NULL], plannedWeek: '2026-W14'),
			$this->getTaskWith(removed: ['arceau' => 5], plannedWeek: '2026-W16')
		), 'le reste se dit après un retrait partiel, et plus rien ne part une fois tout retiré');

		$this->assertEquals([
			[[], ['arceau' => [[12, 40, 0, FALSE]]]],
			[['arceau' => [40, 0]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 60], plannedWeek: '2026-W10', doneWeek: '2026-W12')
		), 'un retrait ne dit pas plus que ce qui était en place, et sa semaine est celle où il est fait');

		$this->assertEquals([
			[[], ['arceau' => [[12, 40, 0, FALSE]]]],
			[['arceau' => [40, 0]], []],
			[[], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W12'),
			$this->getTaskWith(['arceau' => 10], plannedWeek: '2026-W14')
		), 'une pose suivante n\'est pas retirée par ce qui la précède');

	}

	/** La fiche nomme chaque intervention qui retire, la pose dit une fois ce qui part dans la même semaine. */
	public function testRemovalsOfOneWeek(): void {

		$eTask = $this->getTaskWith(['arceau' => 40]);

		$this->assertEquals([
			[[], ['arceau' => [[12, 15, 25, FALSE], [12, 15, 10, FALSE], [12, 10, 0, FALSE]]]],
			[['arceau' => [15, 25]], []],
			[['arceau' => [15, 10]], []],
			[['arceau' => [10, 0]], []],
		], $this->getRemovals(
			$eTask,
			$this->getTaskWith(removed: ['arceau' => 15], plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => 15], plannedWeek: '2026-W11', doneWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2027-W12')
		));

		$this->assertEquals('retrait de 30 en s12, de 10 en s12, 2027', $this->getDeparturesText($eTask));

	}

	/** Ce que l'intervention qui pose un seul matériel dit de ses retraits, avec des espaces simples. */
	private function getDeparturesText(\series\Task|\sequence\Flow $e): string {
		return str_replace('&nbsp;', ' ', ToolUi::getDepartures(array_first($e['toolsDepartures']) ?? []));
	}

	/** Une occurrence qui retire tout, après une autre qui en a retiré une partie, dit ce que la répétition retire en tout. */
	public function testRemovalsOfOneRepeat(): void {

		$this->assertEquals([
			[[], ['arceau' => [[12, 25, 15, FALSE], [14, 15, 0, FALSE]]]],
			[['arceau' => [25, 15]], []],
			[['arceau' => [25, 15]], []],
			[['arceau' => [40, 0]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 1, plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 1, plannedWeek: '2026-W13'),
			$this->getTaskWith(removed: ['arceau' => NULL], repeat: 1, plannedWeek: '2026-W14')
		));

	}

	/** L'année d'un retrait se dit quand ce n'est plus celle de la pose, celle où elle a été faite. */
	public function testDepartureOfAnotherYear(): void {

		$eTask = $this->getTaskWith(['arceau' => 40], plannedWeek: '2026-W45');
		$eTaskDone = $this->getTaskWith(['filet' => 2], plannedWeek: '2026-W50', doneWeek: '2027-W01');

		$this->getRemovals(
			$eTask,
			$eTaskDone,
			$this->getTaskWith(removed: ['arceau' => 25], plannedWeek: '2026-W50', doneWeek: '2027-W02'),
			$this->getTaskWith(removed: ['arceau' => NULL, 'filet' => NULL], plannedWeek: '2027-W10')
		);

		$this->assertEquals(['retrait de 25 en s2, 2027, de 15 en s10, 2027', 'retrait en s10'], [$this->getDeparturesText($eTask), $this->getDeparturesText($eTaskDone)]);

	}

	/** Un nombre qui ne se connait pas ne se dit pas. */
	public function testRemovalsWithoutNumber(): void {

		$this->assertEquals([
			[[], ['arceau' => [[12, 5, NULL, FALSE], [14, NULL, 0, FALSE]]]],
			[['arceau' => [5, NULL]], []],
			[['arceau' => [NULL, 0]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => NULL]),
			$this->getTaskWith(removed: ['arceau' => 5], plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W14')
		), 'posé sans nombre');

		$this->assertEquals([
			[[], ['arceau' => [[12, NULL, 0, FALSE]]]],
			[['arceau' => [NULL, 0]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 0]),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W12')
		), 'posé à 0');

		$this->assertEquals([
			[['arceau' => [5, NULL], 'filet' => [NULL, NULL]], []],
			[['arceau' => [5, NULL]], []],
		], $this->getRemovals(
			$this->getTaskWith(removed: ['arceau' => 5, 'filet' => NULL], series: 0),
			$this->getTaskWith(removed: ['arceau' => 5], plannedWeek: NULL)
		), 'hors série ou sans semaine, le nombre dit par l\'intervention');

	}

	/** Deux poses que le même retrait entame : son nombre ne dit plus ce qui part de chacune. */
	public function testRemovalsShared(): void {

		$departures = ['arceau' => [[12, 25, 25, TRUE], [14, 25, 0, TRUE]]];

		$this->assertEquals([
			[[], $departures],
			[[], $departures],
			[['arceau' => [25, 25]], []],
			[['arceau' => [25, 0]], []],
			[[], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(['arceau' => 10], plannedWeek: '2026-W11'),
			$this->getTaskWith(removed: ['arceau' => 25], plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W14'),
			$this->getTaskWith(['arceau' => 3], series: 2)
		), 'dans la même série, et pas dans une autre');

	}

	/** Chaque occurrence dit ce que sa répétition pose ou retire, qui compte une fois. */
	public function testRemovalsOfARepeat(): void {

		$laid = [[], ['arceau' => [[14, 40, 0, FALSE]]]];

		$this->assertEquals([$laid, $laid, [['arceau' => [40, 0]], []]], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40], repeat: 1),
			$this->getTaskWith(['arceau' => 40], repeat: 1, plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => NULL], plannedWeek: '2026-W14')
		), 'une pose répétée');

		$this->assertEquals([
			[[], ['arceau' => [[12, 25, 15, FALSE]]]],
			[['arceau' => [25, 15]], []],
			[['arceau' => [25, 15]], []],
		], $this->getRemovals(
			$this->getTaskWith(['arceau' => 40]),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 2, plannedWeek: '2026-W12'),
			$this->getTaskWith(removed: ['arceau' => 25], repeat: 2, plannedWeek: '2026-W13')
		), 'un retrait répété ne part qu\'une fois');

	}

}
?>
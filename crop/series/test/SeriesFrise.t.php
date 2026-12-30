<?php
namespace series;
/**
 * Le matériel des étapes d'implantation de la frise du formulaire de série (retour 141) : `actionsTools` n'est pas une
 * colonne, le build le contrôle (Cultivation.e.php), puis CultivationLib::createTasks() et writeTasks() l'écrivent dans
 * les interventions. Les autres interventions de la série n'ont pas de tuile (décidé le 2026-12-04) : la frise ne les
 * crée ni ne les supprime, et elles suivent l'implantation déplacée (CultivationLib::shiftTasks()), sans sortir de la
 * saison de la série (décidé le 2026-12-26).
 *
 * Lancement : dev/test package=series file=SeriesFrise
 */
class SeriesFriseTest extends SeriesFixtureTest {

	/** Une action de culture de la structure, qui sert aux séries ou non. */
	private function createActionCulture(bool $series = TRUE, ?string $name = NULL): \work\Action {

		$this->stopOnClosedTransaction('avant createActionCulture()');

		$eAction = new \work\Action([
			'name' => $name ?? 'Action de la frise '.uniqid(),
			'structure' => $this->eStructure,
			'categories' => [$this->getCategoryCulture()['id']],
			'series' => $series,
			'soil' => FALSE,
		]);

		\work\ActionLib::create($eAction);

		return $eAction;

	}

	/** Du matériel de la structure, rattaché à une action ou à aucune. */
	private function createTool(\work\Action $eAction = new \work\Action()): \work\Tool {

		$this->stopOnClosedTransaction('avant createTool()');

		$eTool = new \work\Tool([
			'name' => 'Matériel de la frise '.uniqid(),
			'structure' => $this->eStructure,
			'action' => $eAction,
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL,
		]);

		\work\ToolLib::create($eTool);

		// `ToolLib::deferred()` est mémoïsé pour le processus : un test d'avant a pu le remplir sans ce matériel
		new \ReflectionProperty(\work\ToolCrud::class, 'cache')->setValue(NULL, []);

		return $eTool;

	}

	/** Le témoin d'une autre structure, posé par le modèle : seule compte la structure que la borne doit écarter. */
	private function createToolForeign(): \work\Tool {

		$this->stopOnClosedTransaction('avant createToolForeign()');

		$eTool = new \work\Tool([
			'name' => 'Matériel témoin '.uniqid(),
			'structure' => $this->getStructureForeign(),
			'action' => new \work\Action(),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL,
			'status' => \work\Tool::ACTIVE,
		]);

		\work\Tool::model()->insert($eTool);

		return $eTool;

	}

	/** La saisie d'une production comme la frise la poste, au rang `$index`. */
	private function getProduction(\plant\Plant $ePlant, array $fields = []): array {

		return $fields + [
			'plant' => (string)$ePlant['id'],
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => '',
			'varieties' => ['variety' => [''], 'varietyCreate' => [''], 'varietyPartPercent' => ['100']],
			'distance' => Cultivation::SPACING,
			'density' => '',
			'rows' => '',
			'plantSpacing' => '',
			'rowSpacing' => '',
			'seedling' => Cultivation::YOUNG_PLANT_BOUGHT,
			'seedlingSeeds' => '',
			'yieldExpected' => '',
			'mainUnit' => Cultivation::KG,
			'actions' => [ACTION_PLANTATION => $this->getSeason().'-W15'],
			'actionsTools' => [],
			'harvestWeeksExpected' => [],
		];

	}

	private function getCreateInput(array $productions, array $series = []): array {

		$input = $series + [
			'structure' => (string)$this->eStructure['id'],
			'season' => (string)$this->getSeason(),
			'name' => 'Série de la frise',
			'cycle' => Series::ANNUAL,
			'mode' => Series::OPEN_FIELD,
			'use' => Series::BLOCK,
			'sequence' => '',
			'areaTarget' => '100',
			'lengthTarget' => '',
			'bedWidth' => '',
			'alleyWidth' => '',
		];

		foreach($productions as $index => $production) {
			foreach($production as $property => $value) {
				$input[$property][$index] = $value;
			}
		}

		return $input;

	}

	// Comme series:doCreate
	private function create(array $input): array {

		$fw = new \FailWatch();

		$prepare = SeriesLib::prepareCreate($input, $this->eStructure, harvestFromInput: TRUE, harvestFromForm: TRUE);

		if($fw->ko()) {
			return [$fw, new Series()];
		}

		[$eSeries, $cCultivation] = $prepare;

		$cFlow = new \Collection();

		if($eSeries['sequence']->notEmpty()) {

			$cFlow = \sequence\FlowLib::getBySequence($eSeries['sequence'], NULL, ['plant' => ['name']]);
			SeriesLib::prepareFlows($eSeries, $cCultivation, $cFlow);

			if($fw->ko()) {
				return [$fw, new Series()];
			}

		}

		SeriesLib::createWithCultivations($eSeries, $cCultivation, $cFlow, 0, harvestsFromFlows: FALSE);

		return [$fw, $eSeries];

	}

	private function getTasks(Series $eSeries, \work\Action $eAction): \Collection {

		return Task::model()
			->select(['id', 'cultivation', 'plannedWeek', 'tools', 'status'])
			->whereSeries($eSeries)
			->whereAction($eAction)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function getSeriesForUpdate(Series $eSeries): Series {

		$eSeriesUpdate = SeriesLib::getById($eSeries['id']);
		$eSeriesUpdate['structure'] = $this->eStructure;

		return $eSeriesUpdate;

	}

	/** La saisie de la modification d'une série d'une production, comme l'écran la poste. */
	private function getUpdateInput(Series $eSeries, array $productions): array {

		$input = [
			'name' => $eSeries['name'],
			'season' => (string)$eSeries['season'],
			'mode' => $eSeries['mode'],
			'use' => $eSeries['use'],
			'sequence' => '',
			'areaTarget' => (string)$eSeries['areaTarget'],
			'lengthTarget' => '',
			'bedWidth' => '',
			'alleyWidth' => '',
		];

		foreach($productions as $index => [$eCultivation, $fields]) {

			$production = $this->getProduction($eCultivation['plant'], $fields);
			$production['cultivation'] = (string)$eCultivation['id'];

			foreach($production as $property => $value) {
				$input[$property][$index] = $value;
			}

		}

		return $input;

	}

	private function update(Series $eSeries, array $input): \FailWatch {

		$fw = new \FailWatch();

		$prepare = SeriesLib::prepareUpdate($eSeries, $input, harvestFromForm: TRUE);

		if($fw->ok()) {
			SeriesLib::updateWithCultivations($eSeries, ...$prepare);
		}

		return $fw;

	}

	public function testCreateWritesToolsAndIgnoresTasks(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		if($this->assertDecorPresent($this->getStructureForeign()->notEmpty(), 'la base porte une autre structure que la '.static::STRUCTURE) === FALSE) {
			return;
		}

		$eAction = $this->createActionCulture();
		$eToolAction = $this->createTool($eAction);
		$eToolFree = $this->createTool();
		$eToolPlantation = $this->createTool($this->getAction(ACTION_PLANTATION));
		$eToolForeign = $this->createToolForeign();

		[$fw, $eSeries] = $this->create($this->getCreateInput([
			$this->getProduction($this->getPlant(), [
				'actionsTools' => [
					ACTION_PLANTATION => [(string)$eToolPlantation['id'], (string)$eToolForeign['id'], (string)$eToolAction['id']],
					// Le mode « plant acheté » n'a pas de semis en pépinière : la clé tombe
					ACTION_SEMIS_PEPINIERE => [(string)$eToolFree['id']],
				],
				// Ce que le « + » de la frise postait avant le 2026-12-04 ne crée plus rien
				'tasks' => [
					'a1' => ['action' => (string)$eAction['id'], 'week' => $this->getSeason().'-W20', 'tools' => [(string)$eToolAction['id']]],
				],
			]),
		]));

		$this->assertTrue($fw->ok(), 'la série se crée : '.$fw);

		$cTaskPlantation = $this->getTasks($eSeries, $this->getAction(ACTION_PLANTATION));

		$this->assertEquals(1, $cTaskPlantation->count(), 'une plantation');
		$this->assertEquals([$eToolPlantation['id']], $cTaskPlantation->first()['tools'], 'la plantation garde son matériel, sans celui d\'une autre structure ni d\'une autre action');

		$this->assertEquals(0, $this->getTasks($eSeries, $this->getAction(ACTION_SEMIS_PEPINIERE))->count(), 'aucun semis en pépinière n\'est créé pour son matériel');

		$this->assertEquals(0, $this->getTasks($eSeries, $eAction)->count(), 'une intervention postée sous `tasks` n\'est pas créée');

	}

	public function testVarietiesToolJoinsTheNurseryTools(): void {

		foreach([ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION] as $fqn) {
			if($this->requireAction($fqn) === FALSE) {
				return;
			}
		}

		$eToolTray = $this->createTool();
		\work\Tool::model()->update($eToolTray, ['routineName' => 'tray', 'routineValue' => ['value' => 77, 'length' => 53, 'width' => 31]]);

		$eToolNursery = $this->createTool($this->getAction(ACTION_SEMIS_PEPINIERE));

		[$fw, $eSeries] = $this->create($this->getCreateInput([
			$this->getProduction($this->getPlant(), [
				'seedling' => Cultivation::YOUNG_PLANT,
				'varietiesUnit' => Cultivation::TRAY,
				'varietiesTool' => (string)$eToolTray['id'],
				'varieties' => ['variety' => [''], 'varietyCreate' => [''], 'varietyPartTray' => [$eToolTray['id'] => ['1']]],
				'seedlingSeeds' => '1',
				'actions' => [ACTION_SEMIS_PEPINIERE => $this->getSeason().'-W10', ACTION_PLANTATION => $this->getSeason().'-W15'],
				'actionsTools' => [ACTION_SEMIS_PEPINIERE => [(string)$eToolNursery['id']]],
			]),
		]));

		$this->assertTrue($fw->ok(), 'la série se crée : '.$fw);

		$tools = $this->getTasks($eSeries, $this->getAction(ACTION_SEMIS_PEPINIERE))->first()['tools'] ?? NULL;

		if($tools !== NULL) {
			sort($tools);
		}

		$expected = [$eToolNursery['id'], $eToolTray['id']];
		sort($expected);

		$this->assertEquals($expected, $tools, 'le semis en pépinière porte le matériel choisi et la plaque des variétés, une fois chacun');

	}

	// Le refus d'une production nomme son rang, d'où l'écran tire la tuile en faute
	public function testRefusalIsWrappedByProductionIndex(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		[$fw] = $this->create($this->getCreateInput([
			$this->getProduction($this->getPlant(), ['actionsTools' => [ACTION_PLANTATION => [\work\Tool::getCreateReference('Semoir '.uniqid())]]]),
			$this->getProduction($this->createPlant(), ['actionsTools' => [ACTION_PLANTATION => [\work\Tool::getCreateReference('')]]]),
		]));

		$this->assertTrue($fw->has('Tool::name.check'), 'le nom vide est refusé : '.$fw);
		$wrappers = array_column($fw->get(), 3);

		$this->assertEquals(['actionsTools[1]['.ACTION_PLANTATION.']'], $wrappers, 'le refus nomme la seconde production et sa tuile, et elle seule');

	}

	/**
	 * Depuis un itinéraire, la tuile d'implantation remplace le matériel de l'intervention de l'itinéraire, et ses autres
	 * interventions, qui n'ont pas de tuile, sont créées avec la série.
	 */
	public function testSequenceFlowToolsAreReplacedAndFlowsKept(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eAction = $this->createActionCulture();
		$eToolFlow = $this->createTool();
		$eToolPosted = $this->createTool();

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		$eFlowPlantation = $this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 15);
		\sequence\Flow::model()->update($eFlowPlantation, ['tools' => [$eToolFlow['id']]]);

		// L'action de la frise ne se lit pas par un fqn : l'intervention de l'itinéraire est posée sur la plantation, puis rattachée à elle
		$eFlowAction = $this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 20);
		\sequence\Flow::model()->update($eFlowAction, ['action' => $eAction]);

		[$fw, $eSeries] = $this->create($this->getCreateInput([
			$this->getProduction($eCrop['plant'], [
				'crop' => (string)$eCrop['id'],
				'actionsTools' => [ACTION_PLANTATION => [(string)$eToolPosted['id']]],
			]),
		], ['sequence' => (string)$eSequence['id'], 'use' => Series::BED, 'bedWidth' => '80', 'alleyWidth' => '40', 'lengthTarget' => '20', 'areaTarget' => '']));

		$this->assertTrue($fw->ok(), 'la série se crée depuis l\'itinéraire : '.$fw);

		$cTaskPlantation = $this->getTasks($eSeries, $this->getAction(ACTION_PLANTATION));

		$this->assertEquals(1, $cTaskPlantation->count(), 'une seule plantation, celle de l\'itinéraire');
		$this->assertEquals([$eToolPosted['id']], $cTaskPlantation->first()['tools'], 'le matériel de la tuile remplace celui de l\'itinéraire');

		$cTask = $this->getTasks($eSeries, $eAction);

		$this->assertEquals(1, $cTask->count(), 'l\'intervention de l\'itinéraire est créée');
		$this->assertEquals($this->getSeason().'-W20', $cTask->first()['plannedWeek'], 'à la semaine de l\'itinéraire');

	}

	/**
	 * La tuile d'implantation propose le matériel posé et dit à part ce que l'intervention retire. Ce retrait, même rattaché
	 * à une autre action, reste sur elle quand la tuile poste son matériel, à la création depuis un itinéraire puis à la
	 * modification.
	 */
	public function testToolsRemovedStayOnTheTask(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE or $this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		$laid = $this->createTool()['id'];
		$posted = $this->createTool()['id'];
		$removed = $this->createTool($this->createActionCulture())['id'];

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		// En direct : le décor pose ce que l'intervention porte déjà quand la tuile s'ouvre
		\sequence\Flow::model()->update($this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 15), [
			'tools' => [$laid, $removed],
			'toolsQuantity' => [$laid => 40, $removed => 25],
			'toolsRemoved' => [$removed],
		]);

		$cCultivation = CultivationLib::getForSequenceForm(
			\sequence\SequenceLib::getById($eSequence['id']),
			$this->eStructure,
			$this->getSeason(),
			\sequence\FlowLib::getBySequence($eSequence, NULL, ['plant' => ['name']])
		);

		$this->assertEquals([ACTION_PLANTATION => [$laid]], $cCultivation->first()['actionsTools'], 'la tuile de l\'itinéraire propose le matériel posé');
		$this->assertEquals([ACTION_PLANTATION => [$removed => ['quantity' => 25, 'left' => NULL]]], $cCultivation->first()['actionsToolsTaken'], 'et dit ce que l\'étape retire');

		$size = ['use' => Series::BED, 'bedWidth' => '80', 'alleyWidth' => '40', 'lengthTarget' => '20', 'areaTarget' => ''];

		[$fw, $eSeries] = $this->create($this->getCreateInput([
			$this->getProduction($eCrop['plant'], [
				'crop' => (string)$eCrop['id'],
				'actionsTools' => [ACTION_PLANTATION => [(string)$posted]],
			]),
		], ['sequence' => (string)$eSequence['id']] + $size));

		if($this->assertTrue($fw->ok(), 'la série se crée depuis l\'itinéraire : '.$fw) === FALSE) {
			return;
		}

		$getUses = fn(): array => \work\ToolLib::getUses(Task::model()
			->select(['tools', 'toolsQuantity', 'toolsRemoved'])
			->whereSeries($eSeries)
			->whereAction($this->getAction(ACTION_PLANTATION))
			->get());

		$this->assertEquals([
			$posted => ['quantity' => NULL, 'removed' => FALSE],
			$removed => ['quantity' => 25, 'removed' => TRUE],
		], $getUses(), 'le matériel de la tuile remplace celui qui était posé, le retrait reste');

		$getIds = function(\Collection $cTool): array {
			$ids = $cTool->getIds();
			sort($ids);
			return $ids;
		};

		// 40 posés avant la plantation, par une intervention qui n'a pas de tuile
		$eTaskLaid = $this->createTaskOf(CultivationLib::getBySeries($eSeries)->first(), $this->getAction(ACTION_FERTILISATION), $this->getSeason().'-W10');
		Task::model()->update($eTaskLaid, ['tools' => [$removed], 'toolsQuantity' => [$removed => 40]]);

		$eSeriesShown = $this->getSeriesForUpdate($eSeries);
		SeriesLib::fillUpdate($eSeriesShown);
		$eCultivation = $eSeriesShown['cCultivation']->first();

		$this->assertEquals([ACTION_PLANTATION => [$posted]], $eCultivation['actionsTools'], 'la tuile de la série propose le matériel posé');
		$this->assertEquals([ACTION_PLANTATION => [$removed => ['quantity' => 25, 'left' => 15]]], $eCultivation['actionsToolsTaken'], 'et dit ce que l\'intervention retire des 40 posés plus tôt');
		$this->assertEquals([$posted, $removed], $getIds($eCultivation['cToolFrise']), 'chaque matériel de la tuile a son nom');

		$postTile = function(int $tool) use($eSeries, $eCultivation, $size): void {

			$eSeriesUpdate = $this->getSeriesForUpdate($eSeries);

			$fw = $this->update($eSeriesUpdate, $size + $this->getUpdateInput($eSeriesUpdate, [
				[$eCultivation, ['actionsTools' => [ACTION_PLANTATION => [(string)$tool]]]],
			]));

			$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		};

		$expected = [
			$laid => ['quantity' => NULL, 'removed' => FALSE],
			$removed => ['quantity' => 25, 'removed' => TRUE],
		];

		$postTile($laid);
		$this->assertEquals($expected, $getUses(), 'le retrait reste, et les 40 que posait l\'étape de l\'itinéraire n\'ont pas suivi');

		// Sans build() : le décor pose le nombre qu'on aurait saisi depuis sur l'intervention
		Task::model()
			->whereSeries($eSeries)
			->whereAction($this->getAction(ACTION_PLANTATION))
			->update(['toolsQuantity' => [$laid => 40, $removed => 25]]);

		$postTile($posted);
		$postTile($laid);
		$this->assertEquals($expected, $getUses(), 'ôté puis remis par la tuile, le matériel est posé, sans nombre');

	}

	/**
	 * Une autre intervention de la production n'a pas de tuile, mais elle suit l'implantation déplacée du même nombre de
	 * semaines, son matériel gardé, jusque dans la saison suivante. Une intervention faite ou sans semaine ne bouge pas, et
	 * `tasks` posté ne déplace ni ne crée rien.
	 */
	public function testUpdateShiftsOtherTasksWithTheImplantation(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eAction = $this->createActionCulture();
		$eTool = $this->createTool($eAction);
		$eToolPlantation = $this->createTool();

		$eCultivation = $this->getCultivation();
		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);

		$eTaskPlantation = $this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W15');

		// Un outil d'une autre action déjà posé sur la plantation reste quand la frise le reposte, comme dans une intervention modifiée
		$eToolKept = $this->createTool($this->createActionCulture());
		Task::model()->update($eTaskPlantation, ['tools' => [$eToolKept['id']]]);

		$eTask = $this->createTaskOf($eCultivation, $eAction, $this->getSeason().'-W20');
		Task::model()->update($eTask, ['tools' => [$eTool['id']]]);

		$eTaskLate = $this->createTaskOf($eCultivation, $eAction, $this->getSeason().'-W52');
		$eTaskDone = $this->createTaskOf($eCultivation, $eAction, $this->getSeason().'-W18', Task::DONE);
		$eTaskUnplanned = $this->createTaskOf($eCultivation, $eAction, NULL);

		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivation, [
				'actions' => [ACTION_PLANTATION => $this->getSeason().'-W17'],
				'actionsTools' => [ACTION_PLANTATION => [(string)$eToolPlantation['id'], (string)$eToolKept['id']]],
				// Ce que la frise postait avant le 2026-12-04 : un déplacement de l'intervention et une intervention neuve
				'tasks' => [
					0 => ['task' => (string)$eTask['id'], 'action' => '', 'week' => $this->getSeason().'-W30', 'tools' => []],
					'a1' => ['action' => (string)$eAction['id'], 'week' => $this->getSeason().'-W30'],
				],
			]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		$cTask = Task::model()
			->select('id', 'plannedWeek', 'doneWeek', 'tools', 'status')
			->whereSeries($eSeries)
			->whereAction($eAction)
			->getCollection(index: 'id');

		$this->assertEquals(4, $cTask->count(), 'aucune intervention créée à côté');
		$this->assertEquals([$this->getSeason().'-W22', [$eTool['id']]], [$cTask[$eTask['id']]['plannedWeek'], $cTask[$eTask['id']]['tools']], 'l\'intervention à faire suit la plantation de deux semaines, matériel gardé, sans tenir compte de `tasks`');
		// La semaine 52 décalée de deux tombe sur la semaine 1 ou 2 de l'année suivante, selon que l'année compte 52 ou 53 semaines
		$this->assertEquals((string)($this->getSeason() + 1), substr($cTask[$eTaskLate['id']]['plannedWeek'], 0, 4), 'l\'année qui suit la saison est admise');
		$this->assertEquals([$this->getSeason().'-W18', $this->getSeason().'-W18'], [$cTask[$eTaskDone['id']]['plannedWeek'], $cTask[$eTaskDone['id']]['doneWeek']], 'l\'intervention faite ne bouge pas');
		$this->assertEquals(NULL, $cTask[$eTaskUnplanned['id']]['plannedWeek'], 'l\'intervention sans semaine reste sans semaine');

		$eTaskPlantationAfter = Task::model()->select('plannedWeek', 'tools')->whereId($eTaskPlantation['id'])->get();

		$this->assertEquals($this->getSeason().'-W17', $eTaskPlantationAfter['plannedWeek'], 'la plantation se déplace');
		$this->assertEquals([$eToolPlantation['id'], $eToolKept['id']], $eTaskPlantationAfter['tools'], 'la plantation à faire prend son matériel et garde l\'outil déjà posé d\'une autre action');

	}

	/** Une semaine d'une année comptée depuis la saison. */
	private function week(int $year, int $week): string {
		return ($this->getSeason() + $year).'-W'.sprintf('%02d', $week);
	}

	private function shift(string $week, int $weeks): string {
		return toWeek($week.' '.sprintf('%+d', $weeks).' WEEK');
	}

	/** La saisie d'une production qui pose son implantation à la semaine `$week`. */
	private function getImplantation(string $fqn, string $week): array {

		return [
			'seedling' => ($fqn === ACTION_SEMIS_DIRECT) ? Cultivation::SOWING : Cultivation::YOUNG_PLANT_BOUGHT,
			'seedlingSeeds' => ($fqn === ACTION_SEMIS_DIRECT) ? '1' : '',
			'actions' => [$fqn => $week],
		];

	}

	/** Un refus par étape, sous sa tuile, qui nomme l'intervention et la semaine où elle irait. */
	private function assertRefusedSeason(array $expected, Series $eSeries, array $input, string $label): void {

		$fails = [];

		try {
			$fails = $this->update($eSeries, $input)->format();
		} catch(\FailAction $action) {
			$fails = $action->getFailWatch()->format();
		}

		$this->assertEquals(array_map(fn(array $refusal) => [
			'Cultivation::actions.season',
			'Avec cette semaine, l\'intervention « '.$refusal[0].' » aurait lieu en semaine '.week_number($refusal[1]).' de '.week_year($refusal[1]).'. Elle doit avoir lieu en '.($this->getSeason() - 1).', '.$this->getSeason().' ou '.($this->getSeason() + 1).', choisissez une autre semaine.',
			$refusal[2]
		], $expected), $fails, $label);

	}

	/**
	 * Une semaine de semis direct ou de plantation qui entrainerait une intervention hors de la saison est refusée. Le refus
	 * nomme celle qui irait le plus loin, et rien de la fiche ne s'enregistre, pas même le nom de la série.
	 */
	public function testUpdateRefusesAShiftAfterTheSeason(): void {
		$this->checkShiftRefused(ACTION_PLANTATION, 1, $this->week(1, 44), $this->week(1, 48));
	}

	public function testUpdateRefusesAShiftBeforeTheSeason(): void {
		$this->checkShiftRefused(ACTION_SEMIS_DIRECT, -1, $this->week(-1, 9), $this->week(-1, 5));
	}

	/** Le décor se pose avant le refus, qui annule la transaction de la fiche. */
	private function checkShiftRefused(string $fqn, int $direction, string $weekNear, string $weekFar): void {

		if($this->requireAction($fqn) === FALSE) {
			return;
		}

		$week = $this->week(0, 25);

		$eCultivation = $this->createCultivation($this->createSeries('Carottes'));
		$eActionFar = $this->createActionCulture(name: '<b>Binage</b>');

		$tasks = [
			'implantation' => $this->createTask($eCultivation, $fqn, Task::TODO, $week),
			// La plus lointaine se pose en premier : le refus ne suit pas l'ordre de saisie
			'far' => $this->createTaskOf($eCultivation, $eActionFar, $weekFar),
			'near' => $this->createTaskOf($eCultivation, $this->createActionCulture(name: 'Paillage'), $weekNear),
			// Une intervention faite ne suit pas l'implantation : sa semaine ne se juge pas
			'done' => $this->createTaskOf($eCultivation, $eActionFar, $this->week($direction, ($direction > 0) ? 52 : 1), Task::DONE),
		];

		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);
		$weeks = $this->getWeeks($eSeries, $tasks);

		$getInput = fn(int $move) => ['name' => 'Navets'] + $this->getUpdateInput($eSeries, [[$eCultivation, $this->getImplantation($fqn, $this->shift($week, $move))]]);

		$this->assertRefusedSeason([
			['&lt;b&gt;Binage&lt;/b&gt;', $this->shift($weekFar, 15 * $direction), 'actions[0]['.$fqn.']']
		], $eSeries, $getInput(15 * $direction), 'trop loin');

		$this->assertEquals($weeks, $this->getWeeks($eSeries, $tasks), 'aucune intervention ne bouge');
		$this->assertEquals('Carottes', SeriesLib::getById($eSeries['id'])['name'], 'la série garde son nom');

		$fw = $this->update($this->getSeriesForUpdate($eCultivation['series']), $getInput(3 * $direction));

		$this->assertTrue($fw->ok(), 'moins loin : '.$fw);
		$this->assertEquals([
			'implantation' => $this->shift($week, 3 * $direction),
			'far' => $this->shift($weekFar, 3 * $direction),
			'near' => $this->shift($weekNear, 3 * $direction),
			'done' => $weeks['done'],
		], $this->getWeeks($eSeries, $tasks), 'les interventions suivent');
		$this->assertEquals('Navets', SeriesLib::getById($eSeries['id'])['name'], 'la série change de nom');

	}

	/** Une intervention déjà hors de la saison y revient avec l'implantation, et ne s'en éloigne pas. */
	public function testUpdateBringsBackATaskAfterTheSeason(): void {
		$this->checkShiftTowardsSeason($this->week(2, 30), 1);
	}

	public function testUpdateBringsBackATaskBeforeTheSeason(): void {
		$this->checkShiftTowardsSeason($this->week(-2, 20), -1);
	}

	private function checkShiftTowardsSeason(string $weekOut, int $away): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$week = $this->week(0, 25);

		$eCultivation = $this->createCultivation($this->createSeries('Carottes'));

		$tasks = [
			$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $week),
			$this->createTaskOf($eCultivation, $this->createActionCulture(name: 'Binage'), $weekOut)
		];

		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);
		$getInput = fn(int $move) => $this->getUpdateInput($eSeries, [[$eCultivation, $this->getImplantation(ACTION_PLANTATION, $this->shift($week, $move))]]);

		$this->assertRefusedSeason([['Binage', $this->shift($weekOut, $away), 'actions[0][plantation]']], $eSeries, $getInput($away), 'plus loin de la saison');

		$fw = $this->update($this->getSeriesForUpdate($eCultivation['series']), $getInput(-2 * $away));

		$this->assertTrue($fw->ok(), 'vers la saison : '.$fw);
		$this->assertEquals([$this->shift($week, -2 * $away), $this->shift($weekOut, -2 * $away)], $this->getWeeks($eSeries, $tasks), 'l\'intervention se rapproche de la saison');

	}

	/** La saison choisie dans le même enregistrement est celle qui juge les interventions. */
	public function testUpdateJudgesTheShiftOnTheNewSeason(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$this->openSeason($this->getSeason() + 1);

		$eCultivation = $this->getCultivation();
		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->week(0, 25));
		$eTask = $this->createTaskOf($eCultivation, $this->createActionCulture(name: 'Binage'), $this->week(1, 48));

		$input = fn(Series $eSeries) => $this->getUpdateInput($eSeries, [[$eCultivation, $this->getImplantation(ACTION_PLANTATION, $this->week(0, 40))]]);

		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);
		$this->assertRefusedSeason([['Binage', $this->shift($this->week(1, 48), 15), 'actions[0][plantation]']], $eSeries, $input($eSeries), 'la saison de la série');

		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);
		$fw = $this->update($eSeries, ['season' => (string)($this->getSeason() + 1)] + $input($eSeries));

		$this->assertTrue($fw->ok(), 'la saison suivante : '.$fw);
		$this->assertEquals([$this->shift($this->week(1, 48), 15)], $this->getWeeks($eSeries, [$eTask]), 'l\'intervention suit');

	}

	/**
	 * Chaque production refusée porte sa phrase sous sa tuile, et une seule refusée retient l'autre. L'intervention posée sur
	 * la série, la plus tardive, suit la première production et ne se juge qu'avec elle.
	 */
	public function testUpdateRefusesEachProduction(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eSeries = $this->createSeries('Carottes et navets');
		$eAction = $this->createActionCulture(name: 'Binage');

		$cultivations = [$this->createCultivation($eSeries, $this->createPlant()), $this->createCultivation($eSeries, $this->createPlant())];

		$tasks = [
			$this->createTask($cultivations[0], ACTION_PLANTATION, Task::TODO, $this->week(0, 25)),
			$this->createTask($cultivations[1], ACTION_PLANTATION, Task::TODO, $this->week(0, 25)),
			$this->createTaskOf($cultivations[0], $eAction, $this->week(1, 44)),
			$this->createTaskOf($cultivations[1], $eAction, $this->week(1, 46)),
			$this->createTaskOf(new Cultivation(['series' => $eSeries, 'plant' => new \plant\Plant()]), $eAction, $this->week(1, 48)),
		];

		$weeks = $this->getWeeks($eSeries, $tasks);

		foreach([
			[[15, 15], [0 => 48, 1 => 46]],
			[[1, 15], [1 => 46]],
			[[15, 1], [0 => 48]],
		] as [$moves, $refused]) {

			$eSeriesUpdate = $this->getSeriesForUpdate($eSeries);
			$expected = [];

			foreach($refused as $index => $week) {
				$expected[] = ['Binage', $this->shift($this->week(1, $week), 15), 'actions['.$index.'][plantation]'];
			}

			$this->assertRefusedSeason($expected, $eSeriesUpdate, $this->getUpdateInput($eSeriesUpdate, [
				[$cultivations[0], $this->getImplantation(ACTION_PLANTATION, $this->shift($this->week(0, 25), $moves[0]))],
				[$cultivations[1], $this->getImplantation(ACTION_PLANTATION, $this->shift($this->week(0, 25), $moves[1]))],
			]), 'déplacées de '.implode(' et ', $moves).' semaines');

			$this->assertEquals($weeks, $this->getWeeks($eSeries, $tasks), 'aucune production ne bouge');

		}

	}

	/** La pépinière déplacée seule ne déplace pas les autres interventions : elles suivent l'implantation. */
	public function testNurseryMoveDoesNotShiftOtherTasks(): void {

		foreach([ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION] as $fqn) {
			if($this->requireAction($fqn) === FALSE) {
				return;
			}
		}

		$eAction = $this->createActionCulture();

		$eCultivation = $this->getCultivation();
		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);

		$eTaskNursery = $this->createTask($eCultivation, ACTION_SEMIS_PEPINIERE, Task::TODO, $this->getSeason().'-W10');
		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W15');
		$eTask = $this->createTaskOf($eCultivation, $eAction, $this->getSeason().'-W20');

		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivation, [
				// Sans plant élevé, le build retire la pépinière des étapes postées
				'seedling' => Cultivation::YOUNG_PLANT,
				'seedlingSeeds' => '1',
				'actions' => [ACTION_SEMIS_PEPINIERE => $this->getSeason().'-W08', ACTION_PLANTATION => $this->getSeason().'-W15'],
			]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);
		$this->assertEquals($this->getSeason().'-W08', Task::model()->select('plannedWeek')->whereId($eTaskNursery['id'])->get()['plannedWeek'], 'la pépinière se déplace');
		$this->assertEquals($this->getSeason().'-W20', Task::model()->select('plannedWeek')->whereId($eTask['id'])->get()['plannedWeek'], 'l\'intervention reste à sa semaine');

	}

	/**
	 * Une série de deux productions, A puis B par espèce, sa plantation posée sur la série en semaine 15, et une autre
	 * intervention en semaine 20 sur A, sur B et sur la série.
	 */
	private function createSharedImplantation(): array {

		$eAction = $this->createActionCulture();

		$eSeries = $this->createSeries('Série de deux productions');

		$ePlantFirst = $this->createPlant();
		$ePlantSecond = $this->createPlant();
		// Le nom du décor se préfixe en base pour fixer l'ordre par espèce, que build() n'a pas à éprouver ici
		\plant\Plant::model()->update($ePlantFirst, ['name' => 'A '.$ePlantFirst['name']]);
		\plant\Plant::model()->update($ePlantSecond, ['name' => 'B '.$ePlantSecond['name']]);

		$eCultivationFirst = $this->createCultivation($eSeries, $ePlantFirst);
		$eCultivationSecond = $this->createCultivation($eSeries, $ePlantSecond);

		// Une intervention posée sur la série n'a ni production ni espèce, que le décor retire en base après coup
		$eTaskPlantation = $this->createTask($eCultivationFirst, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W15');
		Task::model()->update($eTaskPlantation, ['cultivation' => new Cultivation(), 'plant' => new \plant\Plant()]);

		$eTaskSeries = $this->createTaskOf($eCultivationFirst, $eAction, $this->getSeason().'-W20');
		Task::model()->update($eTaskSeries, ['cultivation' => new Cultivation(), 'plant' => new \plant\Plant()]);

		return [
			$this->getSeriesForUpdate($eSeries),
			$eCultivationFirst,
			$eCultivationSecond,
			[
				'plantation' => $eTaskPlantation,
				'first' => $this->createTaskOf($eCultivationFirst, $eAction, $this->getSeason().'-W20'),
				'second' => $this->createTaskOf($eCultivationSecond, $eAction, $this->getSeason().'-W20'),
				'series' => $eTaskSeries,
			],
		];

	}

	/** Les semaines des interventions `$tasks` de la série, sous leurs clés. */
	private function getWeeks(Series $eSeries, array $tasks): array {

		$weeks = Task::model()
			->select('id', 'plannedWeek')
			->whereSeries($eSeries)
			->getCollection()
			->getColumn('plannedWeek', 'id');

		return array_map(fn(Task $eTask) => $weeks[$eTask['id']] ?? NULL, $tasks);

	}

	/**
	 * Une plantation posée sur la série, sans production, arrive dans la saisie de chaque production. Seule la première
	 * du formulaire la déplace et décale ses interventions et celles de la série : la suivante, qui reposte la semaine
	 * chargée, ne la remet pas en place et ne décale pas les siennes en sens inverse.
	 */
	public function testSharedImplantationShiftsOnce(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		[$eSeries, $eCultivationFirst, $eCultivationSecond, $tasks] = $this->createSharedImplantation();

		// La seconde production s'écrit après la première et reposte la semaine chargée
		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivationFirst, ['actions' => [ACTION_PLANTATION => $this->getSeason().'-W17']]],
			[$eCultivationSecond, ['actions' => [ACTION_PLANTATION => $this->getSeason().'-W15']]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		$this->assertEquals([
			'plantation' => $this->getSeason().'-W17',
			'first' => $this->getSeason().'-W22',
			'second' => $this->getSeason().'-W20',
			'series' => $this->getSeason().'-W22',
		], $this->getWeeks($eSeries, $tasks), 'la plantation de la série suit la première production, qui décale les siennes et celles de la série, la seconde garde les siennes');

	}

	/**
	 * La première production qui change d'espèce dans le même enregistrement reste la première : son rang suit l'ordre
	 * du formulaire, pas celui que la base prend en cours d'écriture.
	 */
	public function testSharedImplantationFollowsTheFormOrderWhenThePlantChanges(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		[$eSeries, $eCultivationFirst, $eCultivationSecond, $tasks] = $this->createSharedImplantation();

		$ePlantLast = $this->createPlant();
		// Comme plus haut, le préfixe range l'espèce après celle de B
		\plant\Plant::model()->update($ePlantLast, ['name' => 'Z '.$ePlantLast['name']]);

		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivationFirst, ['plant' => (string)$ePlantLast['id'], 'actions' => [ACTION_PLANTATION => $this->getSeason().'-W17']]],
			[$eCultivationSecond, ['actions' => [ACTION_PLANTATION => $this->getSeason().'-W15']]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		$this->assertEquals([
			'plantation' => $this->getSeason().'-W17',
			'first' => $this->getSeason().'-W22',
			'second' => $this->getSeason().'-W20',
			'series' => $this->getSeason().'-W22',
		], $this->getWeeks($eSeries, $tasks), 'la production passée en Z garde la plantation de la série');

	}

	/** La première production retirée, la suivante porte la plantation de la série et la déplace. */
	public function testSharedImplantationPassesToTheNextProductionWhenTheFirstIsRemoved(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		[$eSeries, , $eCultivationSecond, $tasks] = $this->createSharedImplantation();

		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivationSecond, ['actions' => [ACTION_PLANTATION => $this->getSeason().'-W17']]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		unset($tasks['first']);

		$this->assertEquals([
			'plantation' => $this->getSeason().'-W17',
			'second' => $this->getSeason().'-W22',
			'series' => $this->getSeason().'-W22',
		], $this->getWeeks($eSeries, $tasks), 'la production restante déplace la plantation de la série et décale les siennes et celles de la série');

	}

	/**
	 * Le matériel que la saisie d'une tuile propose de créer (retour 159) arrive sous \work\Tool::getCreateReference() :
	 * il se crée une fois avec la série, même nommé par deux tuiles, et rejoint le matériel de chacune ; le nom d'un
	 * matériel actif reprend ce matériel.
	 */
	public function testCreateNamesNewTools(): void {

		foreach([ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION] as $fqn) {
			if($this->requireAction($fqn) === FALSE) {
				return;
			}
		}

		$eToolExisting = $this->createTool($this->createActionCulture());

		$name = 'Planteuse « neuve » & co '.uniqid();
		$nameOther = 'Bineuse '.uniqid();

		[$fw, $eSeries] = $this->create($this->getCreateInput([
			$this->getProduction($this->getPlant(), [
				'seedling' => Cultivation::YOUNG_PLANT,
				'seedlingSeeds' => '1',
				'actions' => [ACTION_SEMIS_PEPINIERE => $this->getSeason().'-W10', ACTION_PLANTATION => $this->getSeason().'-W15'],
				'actionsTools' => [
					ACTION_SEMIS_PEPINIERE => [
						\work\Tool::getCreateReference($name),
						\work\Tool::getCreateReference($nameOther),
						\work\Tool::getCreateReference($eToolExisting['name'])
					],
					ACTION_PLANTATION => [\work\Tool::getCreateReference(mb_strtoupper($name))],
				],
			]),
		]));

		$this->assertTrue($fw->ok(), 'la série se crée : '.$fw);

		$cTool = \work\Tool::model()
			->select(['id', 'name', 'action', 'routineName', 'status'])
			->whereStructure($this->eStructure)
			->whereName('IN', [$name, $nameOther])
			->getCollection(index: 'name');

		$this->assertEquals(2, $cTool->count(), 'deux matériels créés, le nom tapé dans deux tuiles une seule fois : '.implode(', ', array_keys($cTool->getArrayCopy())));

		if($this->assertDecorPresent($cTool->offsetExists($name), 'le matériel « '.$name.' » est créé sous le nom tapé dans la première tuile') === FALSE) {
			return;
		}

		$eTool = $cTool[$name];

		$this->assertTrue($eTool['action']->empty(), 'le matériel créé ne se rattache à aucune action');
		$this->assertEquals(NULL, $eTool['routineName'], 'ni à une routine');
		$this->assertEquals(\work\Tool::ACTIVE, $eTool['status'], 'il est actif');

		$this->assertEquals([$eTool['id']], $this->getTasks($eSeries, $this->getAction(ACTION_PLANTATION))->first()['tools'], 'la plantation porte le matériel créé par l\'autre tuile');

		$tools = $this->getTasks($eSeries, $this->getAction(ACTION_SEMIS_PEPINIERE))->first()['tools'];
		sort($tools);
		$expected = [$eTool['id'], $cTool[$nameOther]['id'], $eToolExisting['id']];
		sort($expected);

		$this->assertEquals($expected, $tools, 'le semis en pépinière porte les deux matériels créés et le matériel actif de même nom');

	}

	/** En modification, le matériel créé rejoint l'intervention d'implantation que la tuile déplace. */
	public function testUpdateNamesNewTools(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eCultivation = $this->getCultivation();
		$eSeries = $this->getSeriesForUpdate($eCultivation['series']);

		$eTask = $this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W15');

		$name = 'Herse '.uniqid();

		$fw = $this->update($eSeries, $this->getUpdateInput($eSeries, [
			[$eCultivation, [
				'actionsTools' => [ACTION_PLANTATION => [\work\Tool::getCreateReference($name)]],
			]],
		]));

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.$fw);

		$eTool = \work\ToolLib::getActiveByName($this->eStructure, $name);

		$this->assertTrue($eTool->notEmpty(), 'le matériel est créé');
		$this->assertEquals([$eTool['id']], Task::model()->select('tools')->whereId($eTask['id'])->get()['tools'], 'la plantation le porte');

	}

	public function testNewToolRefusals(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$this->stopOnClosedTransaction('avant le produit');

		$routineName = \work\RoutineLib::getProducts()[0];

		// Le produit en concurrence de nom, posé par le modèle : seuls comptent son nom et sa routine de produit, que build() n'éprouve pas ici
		$eToolProduct = new \work\Tool([
			'name' => 'Produit de la frise '.uniqid(),
			'structure' => $this->eStructure,
			'action' => new \work\Action(),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => $routineName,
			'routineValue' => [],
			'status' => \work\Tool::ACTIVE,
		]);

		\work\Tool::model()->insert($eToolProduct);

		$cases = [
			'le nom d\'un produit' => [\work\Tool::getCreateReference($eToolProduct['name']), 'Cultivation::tools.product'],
			'un nom vide' => [\work\Tool::getCreateReference(''), 'Tool::name.check'],
			'un nom trop long' => [\work\Tool::getCreateReference(str_repeat('a', 200)), 'Tool::name.check'],
		];

		foreach($cases as $case => [$reference, $error]) {

			[$fw] = $this->create($this->getCreateInput([
				$this->getProduction($this->getPlant(), [
					'actionsTools' => [ACTION_PLANTATION => [$reference]],
				]),
			]));

			$this->assertTrue($fw->has($error), $case.' est refusé par '.$error.' : '.$fw);

		}

		// Un membre qui planifie écrit la série (Cultivation::canWrite()) sans gérer la structure : buildToolsNew() est sa seule barrière
		$memberCache = new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
		$cMemberOnlineInitial = $memberCache->getValue();
		$eUserInitial = \user\ConnectionLib::getOnline();

		$eUser = new \user\User(['id' => 940000]);
		\user\ConnectionLib::setOnline($eUser);

		// Les propriétés que le chargement d'une structure lit sur son membre, que le produit pose toujours en base
		$memberCache->setValue(NULL, $cMemberOnlineInitial + [
			$eUser['id'] => new \Collection([$this->eStructure['id'] => new \structure\Member([
				'structure' => $this->eStructure['id'],
				'viewSellingSales' => \structure\Member::SALE,
				'viewToolboxFavorites' => NULL,
				'visitedAt' => \Clock::datetime(),
				'role' => new \structure\Role([
					'admin' => FALSE,
					'accounting' => \structure\Role::DENIED,
					'accountingAnalyze' => FALSE,
					'selling' => FALSE,
					'planning' => \structure\Role::FULL,
					'productionAnalyze' => FALSE,
					'productionObserve' => FALSE,
					'commercialisation' => FALSE,
					'commercialisationAnalyze' => FALSE,
				]),
			])]),
		]);

		try {

			[$fw] = $this->create($this->getCreateInput([
				$this->getProduction($this->getPlant(), [
					'actionsTools' => [ACTION_PLANTATION => [\work\Tool::getCreateReference('Matériel du membre '.uniqid())]],
				]),
			]));

			$this->assertTrue($fw->has('Cultivation::tools.create'), 'un membre qui ne gère pas la structure ne crée pas de matériel : '.$fw);

		} finally {
			$memberCache->setValue(NULL, $cMemberOnlineInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$this->assertTrue(AlertUi::getError('Cultivation::tools.create') !== NULL, 'le refus des droits a son message');
		$this->assertTrue(AlertUi::getError('Cultivation::tools.product') !== NULL, 'le refus du nom d\'un produit a son message');

	}

	/** Une intervention de la série d'une action donnée, sur une production ou sur la série seule. */
	private function createTaskOf(Cultivation $eCultivation, \work\Action $eAction, ?string $week, string $status = Task::TODO): Task {

		$this->stopOnClosedTransaction('avant createTaskOf()');

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => $eCultivation['series'],
			'cultivation' => $eCultivation->exists() ? $eCultivation : new Cultivation(),
			'plant' => $eCultivation['plant'],
			'action' => $eAction,
			'category' => $this->getCategoryCulture(),
			'status' => $status,
			'repeatMaster' => new Repeat(),
		]);

		if($status === Task::DONE) {
			$eTask['doneWeek'] = $week;
			$eTask['doneDate'] = NULL;
		} else {
			$eTask['plannedWeek'] = $week;
			$eTask['plannedDate'] = NULL;
		}

		TaskLib::create($eTask);

		return $eTask;

	}

}
?>

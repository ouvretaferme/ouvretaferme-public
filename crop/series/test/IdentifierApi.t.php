<?php
namespace series;

require_once __DIR__.'/../../../framework/dev/test/BooleanIdentifierFixture.php';

/**
 * Un booléen envoyé à la place d'un identifiant est refusé par chaque route de la production qui lit
 * l'identifiant dans le corps avant toute construction.
 *
 * MySQL lit `true` comme 1 : sans la garde de `ModuleModel::acceptWhereValue()`, `"task": true` pose le temps
 * sur l'intervention 1 de la structure et répond 201. La garde rend la requête vide, et c'est à la route de
 * refuser alors. Chaque cas donne donc le numéro 1 à un élément de la structure, sans lequel le refus ne
 * prouverait rien, et finit par la même requête sous le numéro 1, qui passe.
 *
 * Lancement : dev/test package=series file=IdentifierApi
 */
class IdentifierApiTest extends SeriesFixtureTest {

	use \dev\BooleanIdentifierFixture;

	private function requireDecor(): bool {

		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_RECOLTE));

	}

	/** Le premier utilisateur, que `true` désignait, entre dans l'équipe de la structure le temps du cas. */
	private function requireMemberFirst(): bool {

		if($this->assertDecorPresent(\user\User::model()->whereId(1)->exists(), 'le premier utilisateur') === FALSE) {
			return FALSE;
		}

		$this->stopOnClosedTransaction('avant requireMemberFirst()');

		$eMember = new \structure\Member([
			'user' => new \user\User(['id' => 1]),
			'structure' => $this->eStructure,
			'role' => new \structure\Role(),
		]);

		// Hors Lib : seule l'adhésion compte, sans l'invitation ni le rôle que le produit pose avec elle
		\structure\Member::model()->insert($eMember);

		return TRUE;

	}

	private function getTimesheetBody(): array {

		return [
			'user' => $this->getMember()['id'],
			'date' => \Clock::date(),
			'time' => 1.0
		];

	}

	public function testTimesheetTask(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->renumber(new TaskModel(), $this->getTask());

		$this->assertBooleanRefused('timesheet', $this->getTimesheetBody(), 'task', 'unknown_task', fn() => new TimesheetModel()->all());

	}

	public function testTimesheetUser(): void {

		if($this->requireDecor() === FALSE or $this->requireMemberFirst() === FALSE) {
			return;
		}

		$this->assertBooleanRefused('timesheet', ['task' => $this->getTask()['id']] + $this->getTimesheetBody(), 'user', 'unknown_user', fn() => new TimesheetModel()->all());

	}

	/** La route compte les interventions trouvées : une seule envoyée en booléen en trouvait une, et le compte tombait juste. */
	public function testDistributionTasks(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->renumber(new TaskModel(), $this->getTask());

		$this->assertBooleanRefused('timesheet/distribution', $this->getTimesheetBody(), 'tasks', 'unknown_task', fn() => new TimesheetModel()->all());

	}

	/** Dans une liste, le booléen s'ajoute à une intervention que la structure porte. */
	public function testDistributionTasksList(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTask();
		$this->renumber(new TaskModel(), $this->getTask());

		foreach([[TRUE], [1, TRUE], [$eTask['id'], TRUE], [$eTask['id'], FALSE]] as $tasks) {

			$response = $this->callApi('POST', 'timesheet/distribution', body: ['tasks' => $tasks] + $this->getTimesheetBody());
			$label = 'tasks à '.json_encode($tasks);

			$this->assertEquals(404, $response['status'], $label);
			$this->assertEquals(['unknown_task'], array_column($response['body'], 'code'), $label);
			$this->assertEquals(0, new TimesheetModel()->whereTask('IN', [1, $eTask['id']])->count(), $label.' : rien n\'est écrit');

		}

		$response = $this->callApi('POST', 'timesheet/distribution', body: ['tasks' => [$eTask['id'], 1]] + $this->getTimesheetBody());

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals(2, new TimesheetModel()->whereTask('IN', [1, $eTask['id']])->count(), 'un temps par intervention nommée');

	}

	public function testDistributionUser(): void {

		if($this->requireDecor() === FALSE or $this->requireMemberFirst() === FALSE) {
			return;
		}

		$this->assertBooleanRefused('timesheet/distribution', ['tasks' => [$this->getTask()['id']]] + $this->getTimesheetBody(), 'user', 'unknown_user', fn() => new TimesheetModel()->all());

	}

	/** L'itinéraire du décor sous le numéro 1, avec ses cultures. */
	private function getSequenceFirst(): \sequence\Sequence {

		$eSequence = $this->getSequence();

		$this->renumber(new \sequence\SequenceModel(), $eSequence, [[new \sequence\CropModel(), 'sequence']]);

		return $eSequence;

	}

	public function testSequenceCropSequence(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->getSequenceFirst();

		$this->assertBooleanRefused('sequenceCrop', [
			'plant' => $this->createPlant()['id'],
			'distance' => \sequence\Crop::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => NULL,
			'seedlingSeeds' => NULL,
			'yieldExpected' => NULL,
			'mainUnit' => \sequence\Crop::KG,
			'varieties' => [],
			'actions' => []
		], 'sequence', 'unknown_sequence', fn() => new \sequence\CropModel()->all());

	}

	private function getFlowBody(\sequence\Crop $eCrop): array {

		return [
			'crop' => $eCrop['id'],
			'action' => $this->getAction(ACTION_RECOLTE)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'fertilizer' => NULL,
			'seasonOnly' => NULL,
			'seasonStart' => NULL,
			'seasonStop' => NULL,
			'weekOnly' => 8,
			'yearOnly' => 0,
			'weekStart' => NULL,
			'yearStart' => NULL,
			'weekStop' => NULL,
			'yearStop' => NULL,
			'frequency' => NULL
		];

	}

	public function testSequenceFlowSequence(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->getSequenceFirst();

		$this->assertBooleanRefused('sequenceFlow', $this->getFlowBody($this->getCrops($eSequence)->first()), 'sequence', 'unknown_sequence', fn() => new \sequence\FlowModel()->all());

	}

	public function testSequenceFlowCrop(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$this->renumber(new \sequence\CropModel(), $eCrop);

		$this->assertBooleanRefused('sequenceFlow', ['sequence' => $eSequence['id']] + $this->getFlowBody($eCrop), 'crop', 'unknown_crop', fn() => new \sequence\FlowModel()->all());

	}

	/** La culture dit sa série sous la clé de la construction, et non sous celle d'un élément introuvable. */
	public function testCultivationSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->renumber(new SeriesModel(), $this->getSeries());

		$this->assertBooleanRefused('seriesCultivation', [
			'plant' => $this->createPlant()['id'],
			'distance' => Cultivation::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => NULL,
			'seedlingSeeds' => NULL,
			'yieldExpected' => NULL,
			'mainUnit' => Cultivation::KG,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'harvestMonthsExpected' => NULL,
			'harvestWeeksExpected' => NULL,
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => NULL,
			'varieties' => [['variety' => NULL, 'partPercent' => 100]]
		], 'series', 'Cultivation::series.check', fn() => new CultivationModel()->all(), status: 400);

	}

	private function getTaskBody(): array {

		return [
			'status' => Task::TODO,
			'category' => $this->getCategoryCulture()['id'],
			'series' => NULL,
			'cultivation' => NULL,
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'harvestSize' => NULL,
			'harvestUnit' => NULL,
			'fertilizer' => NULL,
			'treatment' => NULL,
			'variety' => NULL,
			'planned' => ['week' => $this->getSeason().'-W20'],
			'timeExpected' => NULL
		];

	}

	public function testTaskSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->getCultivation();

		$this->renumber(new SeriesModel(), $eCultivation['series'], [[new CultivationModel(), 'series']]);

		$this->assertBooleanRefused('task', ['cultivation' => $eCultivation['id']] + $this->getTaskBody(), 'series', 'unknown_series', fn() => new TaskModel()->all());

	}

	public function testTaskCultivation(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->getCultivation();

		$this->renumber(new CultivationModel(), $eCultivation);

		$this->assertBooleanRefused('task', ['series' => $eCultivation['series']['id']] + $this->getTaskBody(), 'cultivation', 'unknown_cultivation', fn() => new TaskModel()->all());

	}

	public function testTaskCategory(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// Une base neuve donne le numéro 1 à une catégorie de la structure, qui demande une culture : le cas le reprend
		$eCategoryFirst = \work\Category::model()
			->select('id')
			->sort(['id' => SORT_ASC])
			->get();

		if($eCategoryFirst->notEmpty() and $eCategoryFirst['id'] === 1) {
			$this->renumber(new \work\CategoryModel(), $eCategoryFirst, id: 999999);
		}

		$eCategory = new \work\Category([
			'name' => 'Catégorie du décor',
			'structure' => $this->eStructure,
			'position' => 5
		]);

		\work\Category::model()->insert($eCategory);

		$this->renumber(new \work\CategoryModel(), $eCategory);

		// Sans build() : la catégorie de l'action est celle que le décor vient de poser
		$eAction = new \work\Action([
			'name' => 'Action du décor',
			'structure' => $this->eStructure,
			'categories' => [1]
		]);

		\work\ActionLib::create($eAction);

		$this->assertBooleanRefused('task', ['action' => $eAction['id']] + $this->getTaskBody(), 'category', 'unknown_category', fn() => new TaskModel()->all());

	}

}
?>

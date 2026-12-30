<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le nombre de chaque matériel d'une intervention et le matériel qu'elle retire, tels qu'un formulaire les poste et que
 * la base les garde : `toolsQuantity` et `toolsRemoved` de `Task::properties()`.
 *
 * Un nombre refusé n'écrit rien. Un matériel que l'intervention ne peut pas retirer s'écarte sans erreur, comme le
 * matériel d'une autre action. L'API ne fait que lire ces deux colonnes (TaskApi) : ce que deviennent leurs valeurs quand
 * elle écrit `tools` est ici.
 *
 * Lancement : dev/test package=series file=TaskTools
 */
class TaskToolsTest extends TaskToolsFixtureTest {

	use \structure\PageReplayFixture;

	const string QUANTITY_REFUSED = 'Task::toolsQuantity.type';
	const string REMOVED_REFUSED = 'Task::toolsQuantity.removed';

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION));
	}

	/**
	 * Enregistre « Modifier une intervention » et rend les refus, vides quand l'intervention est enregistrée.
	 */
	private function update(Task $eTask, array $input, string $actionFqn = ACTION_PLANTATION): array {

		$this->forgetTools();

		$thrown = $this->replayPost('series/task:doUpdate', $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eTask['id'],
			'action' => (string)$this->getAction($actionFqn)['id'],
			'cultivation' => $eTask['cultivation']->empty() ? '' : (string)$eTask['cultivation']['id'],
			'variety' => '',
			'planned' => ['week' => $eTask['plannedWeek']],
			'timeExpected' => '',
			'description' => '',
		]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		$this->assertTrue($thrown instanceof \BackAction, 'l\'intervention est enregistrée : '.$this->describeThrown($thrown));

		return [];

	}

	private function createTaskPlanned(Cultivation $eCultivation = new Cultivation(), string $actionFqn = ACTION_PLANTATION): Task {
		return $this->createTask($eCultivation, $actionFqn, week: $this->getSeason().'-W20');
	}

	/** Une intervention de la série pose 40 arceaux, une autre en retire 25. */
	public function testLaidAndRemoved(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolOther = $this->createTool()['id'];

		$eTaskLaid = $this->createTaskPlanned();
		$eTaskRemoved = $this->createTaskPlanned();

		$this->assertEquals([], $this->update($eTaskLaid, [
			'tools' => [(string)$tool, (string)$toolOther],
			'toolsQuantity' => [$tool => '40', $toolOther => ''],
		]));

		$this->assertEquals([[$tool, $toolOther], [$tool => 40], NULL], $this->readUses($eTaskLaid), 'un nombre laissé vide ne s\'écrit pas');

		$this->assertEquals([], $this->update($eTaskRemoved, [
			'tools' => [(string)$toolOther],
			'toolsRemoved' => [(string)$tool],
			'toolsQuantity' => [$tool => '25'],
		]));

		$this->assertEquals([[$tool, $toolOther], [$tool => 25], [$tool]], $this->readUses($eTaskRemoved), 'le matériel retiré entre dans le matériel de l\'intervention');
		$this->assertEquals([[$tool, $toolOther], [$tool => 40], NULL], $this->readUses($eTaskLaid), 'l\'intervention voisine ne bouge pas');

		// Le retrait se décoche : le matériel sort de l'intervention avec son nombre
		$this->assertEquals([], $this->update($eTaskRemoved, ['tools' => [(string)$toolOther]]));
		$this->assertEquals([[$toolOther], NULL, NULL], $this->readUses($eTaskRemoved));

	}

	public function testQuantitiesRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eTask = $this->createTaskPlanned();
		$this->setUses($eTask, [$tool => 40]);

		foreach(['-1', '65536', '12.5', '1e3', 'dix', ['3']] as $quantity) {

			$label = json_encode($quantity);

			$this->assertEquals([self::QUANTITY_REFUSED], $this->update($eTask, [
				'tools' => [(string)$tool],
				'toolsQuantity' => [$tool => $quantity],
			]), $label);

			$this->assertEquals([[$tool], [$tool => 40], NULL], $this->readUses($eTask), $label.' n\'écrit rien');

		}

		$this->assertEquals([self::QUANTITY_REFUSED], $this->update($eTask, ['tools' => [(string)$tool], 'toolsQuantity' => '40']), 'un nombre sans matériel');

		foreach(['1', '65535'] as $quantity) {
			$this->assertEquals([], $this->update($eTask, ['tools' => [(string)$tool], 'toolsQuantity' => [$tool => $quantity]]), $quantity);
			$this->assertEquals([[$tool], [$tool => (int)$quantity], NULL], $this->readUses($eTask), $quantity);
		}

	}

	/** 0 dit « déjà compté ailleurs » à la pose, et ne veut rien dire au retrait. */
	public function testZero(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eTask = $this->createTaskPlanned();

		$this->assertEquals([], $this->update($eTask, ['tools' => [(string)$tool], 'toolsQuantity' => [$tool => '0']]));
		$this->assertEquals([[$tool], [$tool => 0], NULL], $this->readUses($eTask), '0 s\'écrit, distinct d\'un nombre vide');

		$this->assertEquals([self::REMOVED_REFUSED], $this->update($eTask, ['tools' => [], 'toolsRemoved' => [(string)$tool], 'toolsQuantity' => [$tool => '0']]));
		$this->assertEquals([[$tool], [$tool => 0], NULL], $this->readUses($eTask), 'le retrait refusé n\'écrit rien');

		$this->assertEquals([], $this->update($eTask, ['tools' => [], 'toolsRemoved' => [(string)$tool], 'toolsQuantity' => [$tool => '']]));
		$this->assertEquals([[$tool], NULL, [$tool]], $this->readUses($eTask), 'un retrait sans nombre retire tout');

	}

	/** Seul le matériel de l'intervention garde un nombre : une clé qui n'en est pas un arrêterait l'export de la structure. */
	public function testQuantityKeys(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolOther = $this->createTool()['id'];

		$eTask = $this->createTaskPlanned();

		$this->assertEquals([], $this->update($eTask, [
			'tools' => [(string)$tool],
			'toolsQuantity' => [$tool => '40', $toolOther => '3', 'arceau' => '7', PHP_INT_MAX => '9'],
		]));

		$this->assertEquals([[$tool], [$tool => 40], NULL], $this->readUses($eTask));

	}

	/**
	 * Ce qui se retire est ce que la série cite. Le témoin, cité par une autre intervention de la série, passe à côté de
	 * chaque matériel écarté.
	 */
	public function testOnlyWhatTheSeriesCitesIsRemoved(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolTray = $this->createTool('tray')['id'];
		$toolProduct = $this->createTool('phyto')['id'];
		$toolNever = $this->createTool()['id'];
		$toolSeriesOther = $this->createTool()['id'];

		// Le modèle et non le Lib : le témoin n'existe que pour porter une autre structure
		$eToolForeign = new \work\Tool([
			'structure' => $this->getStructureForeign(),
			'name' => 'Matériel témoin '.uniqid(),
			'action' => new \work\Action(),
			'routineName' => NULL,
			'routineValue' => NULL,
			'status' => \work\Tool::ACTIVE,
		]);
		\work\Tool::model()->insert($eToolForeign);

		$this->setUses($this->createTaskPlanned(), [$tool => 40, $toolTray => 2, $toolProduct => 1, $eToolForeign['id'] => 5]);
		$this->setUses($this->createTaskPlanned($this->createCultivation($this->createSeries('Autre série'))), [$toolSeriesOther => 10]);

		$eTask = $this->createTaskPlanned();

		foreach([
			'un plateau' => $toolTray,
			'un produit' => $toolProduct,
			'un matériel que rien ne cite' => $toolNever,
			'le matériel d\'une autre série' => $toolSeriesOther,
			'le matériel d\'une autre structure' => $eToolForeign['id'],
		] as $label => $toolRefused) {

			$this->assertEquals([], $this->update($eTask, ['toolsRemoved' => [(string)$toolRefused, (string)$tool]]), $label);
			$this->assertEquals([[$tool], NULL, [$tool]], $this->readUses($eTask), $label.' ne se retire pas');

		}

		// La pose disparue, l'intervention garde ce qu'elle retirait
		Task::model()->whereSeries($this->getSeries())->whereId('!=', $eTask['id'])->update(['tools' => []]);

		$this->assertEquals([], $this->update($eTask, ['toolsRemoved' => [(string)$tool]]));
		$this->assertEquals([[$tool], NULL, [$tool]], $this->readUses($eTask), 'le retrait reste sans la pose');

	}

	/** Un matériel réservé à une action se retire depuis n'importe quelle autre. */
	public function testRemovedByAnotherAction(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool();
		\work\ToolLib::update($eTool->merge(['action' => $this->getAction(ACTION_PLANTATION)]), ['action']);

		$this->setUses($this->createTaskPlanned(), [$eTool['id'] => 40]);

		$eTask = $this->createTaskPlanned(actionFqn: ACTION_FERTILISATION);

		$this->assertEquals([], $this->update($eTask, ['tools' => [(string)$eTool['id']]], ACTION_FERTILISATION));
		$this->assertEquals([[], NULL, NULL], $this->readUses($eTask), 'la fertilisation ne pose pas le matériel de la plantation');

		$this->assertEquals([], $this->update($eTask, ['toolsRemoved' => [(string)$eTool['id']]], ACTION_FERTILISATION));
		$this->assertEquals([[$eTool['id']], NULL, [$eTool['id']]], $this->readUses($eTask), 'elle le retire');

	}

	public function testOutOfSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eTask = $this->createTaskOutOfSeries();
		$this->setUses($eTask, [$tool => 40]);

		$this->assertEquals([], $this->update($eTask, [
			'tools' => [(string)$tool],
			'toolsRemoved' => [(string)$tool],
			'toolsQuantity' => [$tool => '12'],
		]));

		$this->assertEquals([[$tool], [$tool => 12], NULL], $this->readUses($eTask), 'hors série, le nombre s\'écrit et rien ne se retire');

	}

	/**
	 * Une intervention passée à la culture d'une autre série y retire ce que cette série cite, et non la sienne. Ce qu'elle
	 * retirait avant de changer de série reste retiré.
	 */
	public function testAnotherSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolTarget = $this->createTool()['id'];

		$eCultivationTarget = $this->createCultivation($this->createSeries('Série d\'arrivée'));

		$this->setUses($this->createTaskPlanned(), [$tool => 40]);
		$this->setUses($this->createTaskPlanned($eCultivationTarget), [$toolTarget => 10]);

		$eTask = $this->createTaskPlanned();

		$this->assertEquals([], $this->update($eTask, [
			'cultivation' => (string)$eCultivationTarget['id'],
			'toolsRemoved' => [(string)$tool, (string)$toolTarget],
		]));

		$eTaskSaved = Task::model()->select(['series'])->whereId($eTask)->get();

		$this->assertTrue($eTaskSaved['series']->is($eCultivationTarget['series']), 'l\'intervention a changé de série');
		$this->assertEquals([[$toolTarget], NULL, [$toolTarget]], $this->readUses($eTask));

		$eTaskRemoved = $this->createTaskPlanned();
		$this->setUses($eTaskRemoved, [], [$tool => 25]);

		$this->assertEquals([], $this->update($eTaskRemoved, [
			'cultivation' => (string)$eCultivationTarget['id'],
			'toolsRemoved' => [(string)$tool],
			'toolsQuantity' => [$tool => '25'],
		]));

		$this->assertEquals([[$tool], [$tool => 25], [$tool]], $this->readUses($eTaskRemoved), 'ce qu\'elle retirait déjà la suit');

	}

	/**
	 * L'API n'écrit que le matériel : le nombre et le retrait de celui qu'elle ôte partent avec lui, ceux du matériel encore
	 * cité restent. Remis plus tard, il est donc posé, sans nombre.
	 */
	public function testToolsReplacedByTheApi(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];
		$hoopLaid = $this->createTool()['id'];
		$net = $this->createTool()['id'];
		$tarp = $this->createTool()['id'];

		$eTask = $this->createTaskPlanned();
		$this->setUses($eTask, [$hoopLaid => 40, $net => 3], [$hoop => 25, $tarp => 2]);

		$put = fn(array $tools): int => $this->callApi('PUT', 'task/{id}', body: ['properties' => ['tools'], 'tools' => $tools], get: ['id' => $eTask['id']])['status'];

		$this->assertEquals(200, $put([$net, $tarp]));
		$this->assertEquals([[$net, $tarp], [$net => 3, $tarp => 2], [$tarp]], $this->readUses($eTask), 'le matériel ôté emporte son nombre et son retrait');

		$this->assertEquals(200, $put([$hoop, $hoopLaid, $net, $tarp]));
		$this->assertEquals([[$hoop, $hoopLaid, $net, $tarp], [$net => 3, $tarp => 2], [$tarp]], $this->readUses($eTask), 'le matériel remis est posé, sans nombre');

		$this->assertEquals(200, $put([]));
		$this->assertEquals([[], NULL, NULL], $this->readUses($eTask), 'plus aucun matériel, plus rien à en dire');

	}

	/** Le nombre et le retrait, qui se jugent sur le matériel, ne s'écrivent pas sans lui. */
	public function testNothingWithoutTools(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eTask = $this->createTaskPlanned();
		$this->setUses($eTask, [$tool => 3]);

		$getTask = fn(): Task => Task::model()->select(Task::getSelection())->whereId($eTask)->get();

		foreach(['toolsRemoved' => [(string)$tool], 'toolsQuantity' => [$tool => '8']] as $property => $value) {

			$eTaskAlone = $getTask();
			$fw = new \FailWatch();
			$properties = new \PropertyList('update');
			$eTaskAlone->build([$property], [$property => $value], $properties);

			$this->assertTrue($fw->ok(), $property.' seul ne lève pas d\'erreur');
			$this->assertFalse($properties->isBuilt($property), $property.' seul ne se construit pas');
			$this->assertEquals($getTask()[$property], $eTaskAlone[$property], $property.' garde sa valeur');

		}

	}

	/** Une intervention créée depuis la série, et répétée : chaque occurrence et la répétition portent les mêmes nombres. */
	public function testCreate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolRemoved = $this->createTool()['id'];

		$eTaskLaid = $this->createTaskPlanned();
		$this->setUses($eTaskLaid, [$toolRemoved => 40]);

		$eCultivation = $this->getCultivation();
		$season = $this->getSeason();

		$thrown = $this->replayPost('series/task:doCreateSheet', [
			'id' => (string)$this->eStructure['id'],
			'series' => (string)$eCultivation['series']['id'],
			'week' => $season.'-W22',
			'when' => $season.'-W22',
			'day' => '',
			'status' => Task::TODO,
			'category' => (string)$this->getCategoryCulture()['id'],
			'action' => (string)$this->getAction(ACTION_FERTILISATION)['id'],
			'cultivation' => [(string)$eCultivation['id']],
			'frequency' => Repeat::W1,
			'stop' => $season.'-W24',
			'tools' => [(string)$tool],
			'toolsRemoved' => [(string)$toolRemoved],
			'toolsQuantity' => [$tool => '2', $toolRemoved => '15'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'l\'intervention est créée : '.$this->describeThrown($thrown));

		$cTask = Task::model()
			->select(['id', 'repeat'])
			->whereSeries($eCultivation['series'])
			->whereId('!=', $eTaskLaid['id'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		if($this->assertTrue($cTask->count() > 1, 'la répétition crée ses occurrences : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$expected = [[$tool, $toolRemoved], [$tool => 2, $toolRemoved => 15], [$toolRemoved]];

		$tasks = $cTask->makeArray(fn(Task $eTask) => $eTask);

		foreach($tasks as $eTask) {
			$this->assertEquals($expected, $this->readUses($eTask), 'chaque occurrence');
		}

		$this->assertEquals($expected, $this->readUses(array_first($tasks)['repeat']), 'la répétition, d\'où naitront les suivantes');

	}

}
?>

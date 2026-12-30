<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le nombre de chaque matériel d'une intervention d'itinéraire et le matériel qu'elle retire, tels qu'un formulaire les
 * poste et que la base les garde : `toolsQuantity` et `toolsRemoved` de `Flow::properties()`, comme `series\TaskTools`
 * pour l'intervention d'une série. Puis le matériel que `sequence/flow:getFields` propose de retirer, comme
 * `series\TaskToolsRemovable`.
 *
 * Lancement : dev/test package=sequence file=FlowTools
 */
class FlowToolsTest extends \series\TaskToolsFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION));
	}

	/** Enregistre une intervention, neuve ou existante, et rend les refus, vides quand elle est enregistrée. */
	private function post(string $path, string $actionExpected, array $input): array {

		$this->forgetTools();

		$thrown = $this->replayPost($path, $input + [
			'structure' => (string)$this->eStructure['id'],
			'action' => (string)$this->getAction(ACTION_PLANTATION)['id'],
			'period' => 'only',
			'weekOnlyWeek' => '20',
			'yearOnly' => '0',
			'description' => '',
		]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		$this->assertTrue($thrown instanceof $actionExpected, 'l\'intervention est enregistrée : '.$this->describeThrown($thrown));

		return [];

	}

	private function update(Flow $eFlow, array $input): array {

		return $this->post('sequence/flow:doUpdate', \ViewAction::class, $input + [
			'id' => (string)$eFlow['id'],
			'crop' => (string)$eFlow['crop']['id'],
		]);

	}

	public function testLaidAndRemoved(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 20);
		$eFlowRemoved = $this->createFlow($eSequence, $eCrop, weekOnly: 30);

		$this->assertEquals([], $this->update($eFlowLaid, ['tools' => [(string)$tool], 'toolsQuantity' => [$tool => '40']]));
		$this->assertEquals([[$tool], [$tool => 40], NULL], $this->readUses($eFlowLaid));

		$this->assertEquals([], $this->update($eFlowRemoved, ['toolsRemoved' => [(string)$tool], 'toolsQuantity' => [$tool => '25']]));
		$this->assertEquals([[$tool], [$tool => 25], [$tool]], $this->readUses($eFlowRemoved));

		$this->assertEquals(
			[$tool => ['quantity' => 25, 'removed' => TRUE]],
			FlowLib::getBySequence($eSequence)->find(fn(Flow $eFlow) => $eFlow->is($eFlowRemoved), limit: 1)['toolsUses'],
			'l\'itinéraire rend ce que chaque intervention pose et retire'
		);

	}

	public function testRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eSequence = $this->getSequence();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first());
		$this->setUses($eFlow, [$tool => 40]);

		foreach(['-1', '65536', '12.5', 'dix', ['3']] as $quantity) {
			$this->assertEquals(['Flow::toolsQuantity.type'], $this->update($eFlow, ['tools' => [(string)$tool], 'toolsQuantity' => [$tool => $quantity]]), json_encode($quantity));
			$this->assertEquals([[$tool], [$tool => 40], NULL], $this->readUses($eFlow), json_encode($quantity).' n\'écrit rien');
		}

		$this->assertEquals(['Flow::toolsQuantity.removed'], $this->update($eFlow, ['toolsRemoved' => [(string)$tool], 'toolsQuantity' => [$tool => '0']]));
		$this->assertEquals([[$tool], [$tool => 40], NULL], $this->readUses($eFlow), 'retirer 0 n\'écrit rien');

		$this->assertEquals([], $this->update($eFlow, ['tools' => [(string)$tool], 'toolsQuantity' => [$tool => '0', 'arceau' => '7']]));
		$this->assertEquals([[$tool], [$tool => 0], NULL], $this->readUses($eFlow), 'poser 0 s\'écrit, et une clé qui n\'est pas du matériel de l\'intervention s\'écarte');

	}

	/** L'API n'écrit que le matériel, avec l'action : ce que l'intervention disait de celui qu'elle ôte part avec lui. */
	public function testToolsReplacedByTheApi(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];
		$net = $this->createTool()['id'];
		$tarp = $this->createTool()['id'];

		$eSequence = $this->getSequence();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first());
		$this->setUses($eFlow, [$net => 3], [$hoop => 25, $tarp => 2]);

		$put = fn(array $tools): int => $this->callApi('PUT', 'sequenceFlow/{id}', body: [
			'properties' => ['action', 'methods', 'tools', 'products', 'fertilizer'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [],
			'tools' => $tools,
			'products' => [],
			'fertilizer' => NULL,
		], get: ['id' => $eFlow['id']])['status'];

		$this->assertEquals(200, $put([$net, $tarp]));
		$this->assertEquals([[$net, $tarp], [$net => 3, $tarp => 2], [$tarp]], $this->readUses($eFlow), 'le matériel ôté emporte son nombre et son retrait');

		$this->assertEquals(200, $put([$hoop, $net, $tarp]));
		$this->assertEquals([[$hoop, $net, $tarp], [$net => 3, $tarp => 2], [$tarp]], $this->readUses($eFlow), 'le matériel remis est posé, sans nombre');

	}

	/** Ce qui se retire est ce que l'itinéraire cite, à la création comme en modification. */
	public function testOnlyWhatTheSequenceCitesIsRemoved(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];
		$toolTray = $this->createTool('tray')['id'];
		$toolProduct = $this->createTool('phyto')['id'];
		$toolSequenceOther = $this->createTool()['id'];

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$this->setUses($this->createFlow($eSequence, $eCrop), [$tool => 40, $toolTray => 2, $toolProduct => 1]);

		$eSequenceOther = $this->createSequence(1, 'Autre itinéraire du décor');
		$this->setUses($this->createFlow($eSequenceOther, $this->getCrops($eSequenceOther)->first()), [$toolSequenceOther => 10]);

		$toolsPosted = array_map(strval(...), [$toolTray, $toolProduct, $toolSequenceOther, $tool]);

		$eFlow = $this->createFlow($eSequence, $eCrop, weekOnly: 30);

		$this->assertEquals([], $this->update($eFlow, ['toolsRemoved' => $toolsPosted]));
		$this->assertEquals([[$tool], NULL, [$tool]], $this->readUses($eFlow), 'en modification');

		$this->assertEquals([], $this->post('sequence/flow:doCreate', \ReloadAction::class, [
			'sequence' => (string)$eSequence['id'],
			'crop' => (string)$eCrop['id'],
			'weekOnlyWeek' => '32',
			'toolsRemoved' => $toolsPosted,
			'toolsQuantity' => [$tool => '12'],
		]));

		$eFlowCreated = Flow::model()->select(['id'])->whereSequence($eSequence)->whereWeekOnly(32)->get();

		if($this->assertTrue($eFlowCreated->notEmpty(), 'l\'intervention est créée') === FALSE) {
			return;
		}

		$this->assertEquals([[$tool], [$tool => 12], [$tool]], $this->readUses($eFlowCreated), 'à la création');

	}

	private function replayFields(array $input, \stdClass $data): \Throwable {

		$this->forgetTools();

		return $this->replayPage('sequence/flow:getFields', NULL, 'POST', \user\ConnectionLib::getOnline(), $input + [
			'structure' => (string)$this->eStructure['id'],
			'action' => (string)$this->getAction(ACTION_PLANTATION)['id'],
			'season' => '',
			'year' => '0',
			'week' => '30',
		], data: $data);

	}

	/** Le matériel proposé, `[matériel => [coché, nombre enregistré, nombre en place]]`, par identifiant croissant. */
	private function getRemovable(array $input): ?array {

		$data = new \stdClass();
		$thrown = $this->replayFields($input, $data);

		if($this->assertTrue($thrown instanceof \ViewAction, 'les champs se rendent : '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		$tools = [];

		foreach($data->eFlow['cToolRemovable'] as $eTool) {
			$tools[$eTool['id']] = [$eTool['removed'], $eTool['quantity'], $eTool['inPlace']];
		}

		ksort($tools);

		return $tools;

	}

	/** Ce qui est en place à la saison, l'année et la semaine choisies, sous une autre action aussi. */
	public function testRemovable(): void {

		if($this->requireDecor() === FALSE or $this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		[$tool, $toolYear, $toolSeason] = array_map(fn() => $this->createTool()['id'], range(1, 3));

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$this->setUses($this->createFlow($eSequence, $eCrop, weekOnly: 20), [$tool => 40]);

		$eFlowYear = $this->createFlow($eSequence, $eCrop, weekOnly: 5);
		$this->setUses($eFlowYear, [$toolYear => 7]);

		$eFlowSeason = $this->createFlow($eSequence, $eCrop, weekOnly: 2);
		$this->setUses($eFlowSeason, [$toolSeason => 9]);

		// Sans build() : l'année et la saison ne sont que la place de ces deux poses dans l'itinéraire
		Flow::model()->update($eFlowYear, ['yearOnly' => 1]);
		Flow::model()->update($eFlowSeason, ['seasonOnly' => 2]);

		$creation = ['sequence' => (string)$eSequence['id']];

		$this->assertEquals([], $this->getRemovable($creation + ['week' => '10']), 'rien n\'est encore posé');
		$this->assertEquals([$tool => [FALSE, NULL, 40]], $this->getRemovable($creation), 'la même année');
		$this->assertEquals([$tool => [FALSE, NULL, 40]], $this->getRemovable($creation + ['year' => '1', 'week' => '4']), 'l\'année suivante, avant sa pose');
		$this->assertEquals([$tool => [FALSE, NULL, 40], $toolYear => [FALSE, NULL, 7]], $this->getRemovable($creation + ['year' => '1', 'week' => '5']), 'l\'année suivante, la semaine de sa pose');
		$this->assertEquals(
			[$tool => [FALSE, NULL, 40], $toolYear => [FALSE, NULL, 7], $toolSeason => [FALSE, NULL, 9]],
			$this->getRemovable($creation + ['season' => '2', 'week' => '3']),
			'la saison suivante'
		);
		$this->assertEquals([], $this->getRemovable($creation + ['week' => '']), 'sans semaine');

		$eFlow = $this->createFlow($eSequence, $eCrop, weekOnly: 30);
		$this->setUses($eFlow, [$toolYear => 3], [$tool => 25]);

		$modification = ['id' => (string)$eFlow['id']];

		$this->assertEquals([$tool => [TRUE, 25, 40]], $this->getRemovable($modification), 'une étape enregistrée');
		$this->assertEquals([$tool => [TRUE, 25, 40]], $this->getRemovable($modification + ['action' => (string)$this->getAction(ACTION_FERTILISATION)['id']]), 'sous une autre action');
		$this->assertEquals([$tool => [TRUE, 25, NULL]], $this->getRemovable($modification + ['week' => '']), 'sans semaine, ce qu\'elle retire reste coché');

	}

	/** Le matériel d'un itinéraire ne se lit que dans sa structure, et une étape enregistrée ne change pas d'itinéraire. */
	public function testNothingFromElsewhere(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		[$tool, $toolForeign, $toolOther] = array_map(fn() => $this->createTool()['id'], range(1, 3));

		$create = function(string $name, int $tool): Sequence {
			$eSequence = $this->createSequence(1, $name);
			$this->setUses($this->createFlow($eSequence, $this->getCrops($eSequence)->first()), [$tool => 10]);
			return $eSequence;
		};

		$eSequence = $create('Itinéraire du décor', $tool);
		$eSequenceOther = $create('Autre itinéraire du décor', $toolOther);
		$eSequenceForeign = $create('Itinéraire d\'une autre structure', $toolForeign);

		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first(), weekOnly: 30);
		$eFlowForeign = $this->createFlow($eSequenceForeign, $this->getCrops($eSequenceForeign)->first(), weekOnly: 30);

		// Sans build() ni Lib : des lignes d'une autre structure, qu'aucun des deux ne laisserait poser
		Sequence::model()->update($eSequenceForeign, ['structure' => $this->getStructureForeign()]);
		Flow::model()->update($eFlowForeign, ['structure' => $this->getStructureForeign()]);

		$refused = [
			'sans itinéraire' => [\NotExistsAction::class, []],
			'un itinéraire d\'une autre structure' => [\NotAllowedAction::class, ['sequence' => (string)$eSequenceForeign['id']]],
			'une étape d\'une autre structure' => [\NotAllowedAction::class, ['id' => (string)$eFlowForeign['id']]],
		];

		foreach($refused as $label => [$expected, $input]) {
			$this->assertEquals($expected, get_class($this->replayFields($input, new \stdClass())), $label);
		}

		$this->assertEquals([$toolOther], array_keys($this->getRemovable(['sequence' => (string)$eSequenceOther['id']]) ?? []), 'le témoin, un autre itinéraire de la structure');
		$this->assertEquals([$tool], array_keys($this->getRemovable(['id' => (string)$eFlow['id'], 'sequence' => (string)$eSequenceOther['id']]) ?? []), 'cet itinéraire posté avec une étape enregistrée');

	}

}
?>

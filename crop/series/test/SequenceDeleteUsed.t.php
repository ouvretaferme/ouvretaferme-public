<?php
namespace series;

/**
 * La suppression d'une espèce, d'une variété ou d'une action ne parle d'itinéraire technique que si un itinéraire la
 * retient. Retenue aussi par une série ou une intervention, elle rend le seul refus des séries. Un itinéraire d'une autre
 * structure qui porte le même numéro ne retient rien.
 *
 * Lancement : dev/test package=series file=SequenceDeleteUsed
 */
class SequenceDeleteUsedTest extends SeriesFixtureTest {

	public function testPlantOfASequenceIsNotDeleted(): void {

		$ePlant = $this->getPlantOfSequence($this->createSequence(1));

		$fw = new \FailWatch();

		\plant\PlantLib::delete($ePlant);

		$this->assertRefusals($fw, ['Plant::deleteUsedSequence']);
		$this->assertTrue(\plant\Plant::model()->whereId($ePlant['id'])->exists(), 'l\'espèce reste');
		$this->assertTrue(str_contains(\plant\AlertUi::getError('Plant::deleteUsedSequence'), 'itinéraire'), 'le refus nomme l\'itinéraire');

	}

	public function testPlantOfASeriesIsNotDeleted(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$ePlant = $this->createPlant();
		$this->createCultivation(ePlant: $ePlant);

		$fw = new \FailWatch();

		\plant\PlantLib::delete($ePlant);

		$this->assertRefusals($fw, ['Plant::deleteUsed']);
		$this->assertTrue(\plant\Plant::model()->whereId($ePlant['id'])->exists(), 'l\'espèce reste');
		$this->assertFalse(str_contains(\plant\AlertUi::getError('Plant::deleteUsed'), 'itinéraire'), 'le refus ne nomme pas l\'itinéraire');

	}

	public function testPlantOfBothIsRefusedOnce(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$ePlant = $this->getPlantOfSequence($this->createSequence(1));
		$this->createCultivation(ePlant: $ePlant);

		$fw = new \FailWatch();

		\plant\PlantLib::delete($ePlant);

		$this->assertRefusals($fw, ['Plant::deleteUsed']);
		$this->assertTrue(\plant\Plant::model()->whereId($ePlant['id'])->exists(), 'l\'espèce reste');

	}

	public function testVarietyNamesWhatHoldsIt(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$ePlant = $this->getPlantOfSequence($eSequence);
		$eCrop = $this->getCrops($eSequence)->first();

		$eVarietySequence = $this->createVariety($ePlant);
		$this->createSliceCrop($eCrop, $eVarietySequence);

		$eCultivation = $this->createCultivation(ePlant: $ePlant);

		$eVarietySeries = $this->createVariety($ePlant);
		$this->createSlice($eCultivation, $eVarietySeries, 50.0);

		$fw = new \FailWatch();

		\plant\VarietyLib::delete($eVarietySequence);

		$this->assertRefusals($fw, ['Variety::deleteUsedSequence']);
		$this->assertTrue(\plant\Variety::model()->whereId($eVarietySequence['id'])->exists(), 'la variété de l\'itinéraire reste');

		$fw = new \FailWatch();

		\plant\VarietyLib::delete($eVarietySeries);

		$this->assertRefusals($fw, ['Variety::deleteUsed']);
		$this->assertTrue(\plant\Variety::model()->whereId($eVarietySeries['id'])->exists(), 'la variété de la série reste');

		$this->createSlice($eCultivation, $eVarietySequence, 50.0);

		$fw = new \FailWatch();

		\plant\VarietyLib::delete($eVarietySequence);

		$this->assertRefusals($fw, ['Variety::deleteUsed']);

		$this->assertTrue(str_contains(\plant\AlertUi::getError('Variety::deleteUsedSequence'), 'itinéraire'), 'le refus nomme l\'itinéraire');
		$this->assertFalse(str_contains(\plant\AlertUi::getError('Variety::deleteUsed'), 'itinéraire'), 'le refus ne nomme pas l\'itinéraire');

	}

	public function testActionNamesWhatHoldsIt(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$eActionSequence = $this->createActionFree();
		$this->useInFlow($eActionSequence);

		$eActionSeries = $this->createActionFree();
		$this->useInTask($eActionSeries);

		$fw = new \FailWatch();

		\work\ActionLib::delete($eActionSequence);

		$this->assertRefusals($fw, ['Action::deleteUsedSequence']);
		$this->assertTrue(\work\Action::model()->whereId($eActionSequence['id'])->exists(), 'l\'action de l\'itinéraire reste');

		$fw = new \FailWatch();

		\work\ActionLib::delete($eActionSeries);

		$this->assertRefusals($fw, ['Action::deleteUsed']);
		$this->assertTrue(\work\Action::model()->whereId($eActionSeries['id'])->exists(), 'l\'action de l\'intervention reste');

		$this->useInTask($eActionSequence);

		$fw = new \FailWatch();

		\work\ActionLib::delete($eActionSequence);

		$this->assertRefusals($fw, ['Action::deleteUsed']);

		$this->assertTrue(str_contains(\work\AlertUi::getError('Action::deleteUsedSequence', []), 'itinéraire'), 'le refus nomme l\'itinéraire');
		$this->assertFalse(str_contains(\work\AlertUi::getError('Action::deleteUsed', []), 'itinéraire'), 'le refus ne nomme pas l\'itinéraire');

	}

	/** Les témoins gardent le numéro de l'espèce, de la variété et de l'action, sous une autre structure. */
	public function testSequenceOfAnotherStructureHoldsNothing(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$eStructureForeign = $this->getStructureForeign();

		$eSequence = $this->createSequence(1);
		$ePlant = $this->getPlantOfSequence($eSequence);
		// Les trois lignes changent de structure sans build() : aucun geste ne la change, le décor imite celle d'une autre structure
		\sequence\Crop::model()->update($this->getCrops($eSequence)->first(), ['structure' => $eStructureForeign]);

		$eVariety = $this->createVariety();
		$eSlice = $this->createSliceCrop($this->getCrops($this->getSequence())->first(), $eVariety);
		\sequence\Slice::model()->update($eSlice, ['structure' => $eStructureForeign]);

		$eAction = $this->createActionFree();
		$eFlow = $this->useInFlow($eAction);
		\sequence\Flow::model()->update($eFlow, ['structure' => $eStructureForeign]);

		$fw = new \FailWatch();

		\plant\PlantLib::delete($ePlant);
		\plant\VarietyLib::delete($eVariety);
		\work\ActionLib::delete($eAction);

		$this->assertRefusals($fw, []);
		$this->assertFalse(\plant\Plant::model()->whereId($ePlant['id'])->exists(), 'l\'espèce est supprimée');
		$this->assertFalse(\plant\Variety::model()->whereId($eVariety['id'])->exists(), 'la variété est supprimée');
		$this->assertFalse(\work\Action::model()->whereId($eAction['id'])->exists(), 'l\'action est supprimée');

	}

	public function testApiNamesTheSequence(): void {

		$ePlant = $this->getPlantOfSequence($this->createSequence(1));

		$response = $this->callApi('DELETE', 'plant/{id}', get: ['id' => $ePlant['id']]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Plant::deleteUsedSequence', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(\plant\AlertUi::getError('Plant::deleteUsedSequence'), $response['body'][0]['message'] ?? NULL);
		$this->assertTrue(\plant\Plant::model()->whereId($ePlant['id'])->exists(), 'l\'espèce reste');

	}

	private function assertRefusals(\FailWatch $fw, array $refusals): void {

		$this->assertEquals($refusals, array_column($fw->get(), 1));

	}

	private function getPlantOfSequence(\sequence\Sequence $eSequence): \plant\Plant {

		return \plant\Plant::model()
			->select(\plant\Plant::getSelection())
			->whereId($this->getCrops($eSequence)->first()['plant'])
			->get();

	}

	/** Une action sans `fqn` : seule une action libre de la structure se supprime. */
	private function createActionFree(): \work\Action {

		$eAction = new \work\Action([
			'name' => 'Action du décor '.uniqid(),
			'structure' => $this->eStructure,
			'categories' => [$this->getCategoryCulture()['id']],
		]);

		\work\ActionLib::create($eAction);

		return \work\Action::model()
			->select(\work\Action::getSelection())
			->whereId($eAction['id'])
			->get();

	}

	private function useInFlow(\work\Action $eAction): \sequence\Flow {

		$eSequence = $this->getSequence();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first());

		// Sans build() : createFlow() désigne l'action par son fqn, qu'une action libre n'a pas
		\sequence\Flow::model()->update($eFlow, ['action' => $eAction]);

		return $eFlow;

	}

	private function useInTask(\work\Action $eAction): void {

		$eTask = $this->createTask();

		// Sans build() : createTask() désigne l'action par son fqn, qu'une action libre n'a pas
		Task::model()->update($eTask, ['action' => $eAction]);

	}

}
?>

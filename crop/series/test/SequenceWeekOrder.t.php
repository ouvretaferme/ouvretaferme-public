<?php
namespace series;

/**
 * Dans une semaine, l'itinéraire à l'écran (`\sequence\FlowLib::reorder()`), la série qu'il crée et le matériel en place
 * (`\work\ToolLib::getInPlace()`) suivent le même ordre : la position choisie, puis l'ordre de création à position égale
 * ou absente.
 *
 * PHP trie autrement au-delà de seize éléments : un tri qui ne rend pas 0 à égalité garde l'ordre d'une petite semaine et
 * mélange une grande.
 *
 * Lancement : dev/test package=series file=SequenceWeekOrder
 */
class SequenceWeekOrderTest extends TaskToolsFixtureTest {

	/** Un itinéraire qui plante en semaine 18, et rien d'autre. */
	private function createSequencePlanted(): \sequence\Sequence {

		$eSequence = $this->createSequence(1, 'Itinéraire à ranger '.uniqid());

		$this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_PLANTATION, 18);

		return $eSequence;

	}

	/**
	 * Les interventions de la semaine 20, nommées par leur description et créées dans l'ordre donné, `[nom => position]`.
	 *
	 * @return array [nom => intervention]
	 */
	private function createWeek(\sequence\Sequence $eSequence, array $positions): array {

		$eCrop = $this->getCrops($eSequence)->first();
		$flows = [];

		foreach($positions as $name => $position) {

			$eFlow = $this->createFlow($eSequence, $eCrop, ACTION_FERTILISATION, 20);

			// En direct : seul un glisser-déposer pose une position, et il numérote toute la semaine
			\sequence\Flow::model()->update($eFlow, ['description' => $name, 'positionOnly' => $position]);

			$flows[$name] = $eFlow;

		}

		return $flows;

	}

	/** Les noms de la semaine 20, dans l'ordre où l'itinéraire les montre. */
	private function readScreen(\sequence\Sequence $eSequence): array {

		$events = \sequence\FlowLib::reorder($eSequence, \sequence\FlowLib::getBySequence($eSequence));

		return array_values(array_map(fn(array $event): string => $event['flow']['description'], $events[0][0][20]));

	}

	private function createSeriesFromSequence(\sequence\Sequence $eSequence): Series {

		$create = $this->callApi('POST', 'series', body: ['season' => $this->getSeason(), 'sequence' => $eSequence['id'], 'lengthTarget' => 25]);

		if($this->assertEquals(201, $create['status'], json_encode($create['body'])) === FALSE) {
			return new Series();
		}

		return SeriesLib::getById($create['body']['id']);

	}

	/** Les noms des interventions d'une lecture, dans son ordre, sans la plantation qui n'en a pas. */
	private function getNames(\Collection $c): array {

		$names = [];

		foreach($c as $e) {
			if($e['description'] !== NULL) {
				$names[] = $e['description'];
			}
		}

		return $names;

	}

	public function testManyWithoutPosition(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION)) === FALSE) {
			return;
		}

		$names = array_map(fn(int $number): string => 'Intervention '.$number, range(1, 24));

		$eSequence = $this->createSequencePlanted();
		$this->createWeek($eSequence, array_fill_keys($names, NULL));

		$this->assertEquals($names, $this->readScreen($eSequence), 'l\'itinéraire à l\'écran');

		$eSeries = $this->createSeriesFromSequence($eSequence);

		if($eSeries->empty()) {
			return;
		}

		$this->assertEquals($names, $this->getNames(TaskLib::getBySeries($eSeries)), 'la série créée');

	}

	/**
	 * « Pose » et « Retrait » portent la même position, et le matériel en place dépend de celui des deux qui passe d'abord.
	 */
	public function testEqualPositions(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION)) === FALSE) {
			return;
		}

		$hoop = $this->createTool()['id'];

		$eSequence = $this->createSequencePlanted();

		$flows = $this->createWeek($eSequence, ['Sans position' => NULL, 'Pose' => 1, 'Retrait' => 1, 'Avant' => 0, 'Fin' => NULL]);

		$this->setUses($flows['Pose'], [$hoop => 40]);
		$this->setUses($flows['Retrait'], [], [$hoop => 25]);

		$this->forgetTools();

		$names = ['Avant', 'Pose', 'Retrait', 'Sans position', 'Fin'];
		$inPlaceExpected = ['Avant' => [], 'Pose' => [$hoop => 40], 'Retrait' => [$hoop => 15], 'Sans position' => [$hoop => 15], 'Fin' => [$hoop => 15]];

		$this->assertEquals($names, $this->readScreen($eSequence), 'l\'itinéraire à l\'écran');
		$this->assertEquals($inPlaceExpected, $this->readInPlace(\sequence\FlowLib::getBySequence($eSequence)), 'le matériel en place dans l\'itinéraire');

		$eSeries = $this->createSeriesFromSequence($eSequence);

		if($eSeries->empty()) {
			return;
		}

		$cTask = TaskLib::getBySeries($eSeries);

		$this->assertEquals($names, $this->getNames($cTask), 'la série créée');
		$this->assertEquals($inPlaceExpected, $this->readInPlace($cTask), 'le matériel en place dans la série');

	}

	/** Le matériel en place après chaque intervention nommée, `[nom => [matériel => nombre]]`, dans l'ordre du calcul. */
	private function readInPlace(\Collection $c): array {

		$names = array_column($c->makeArray(fn(\Element $e): array => ['id' => $e['id'], 'name' => $e['description']]), 'name', 'id');
		$output = [];

		foreach(\work\ToolLib::getInPlace($this->eStructure, $c) as $id => $quantities) {
			if($names[$id] !== NULL) {
				$output[$names[$id]] = $quantities;
			}
		}

		return $output;

	}

}
?>

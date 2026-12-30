<?php
namespace series;

/**
 * Une plantation qui change de série emmène la semaine de départ qu'elle donnait.
 *
 * La semaine de départ d'une culture et le temps en planche d'une série se lisent de colonnes calculées sur les
 * interventions. « Changer de série » ne les recalculait pas : la série quittée gardait la semaine de la plantation
 * partie et tenait encore sa planche, et la série rejointe ne les prenait pas.
 *
 * Lancement : dev/test package=series file=TaskMoveStart
 */
class TaskMoveStartTest extends \planning\HarvestFixtureTest {

	/** La première plantation part : la série quittée commence à la suivante, la série rejointe à celle qui arrive. */
	public function testBothSeriesFollowTheMove(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();

		$eCultivationFrom = $this->createCultivation($this->createSeries('Série quittée'), $ePlant);
		$eCultivationTo = $this->createCultivation($this->createSeries('Série rejointe'), $ePlant);

		$eTask = $this->createTask($eCultivationFrom, ACTION_PLANTATION, Task::TODO, $this->getWeek(14));
		$this->createTask($eCultivationFrom, ACTION_SEMIS_DIRECT, Task::TODO, $this->getWeek(20));
		$this->createTask($eCultivationTo, ACTION_PLANTATION, Task::TODO, $this->getWeek(30));

		$this->assertEquals([14, Cultivation::PLANTING, 14, 20], $this->getStart($eCultivationFrom), 'la série quittée commence en semaine 14 avant le déplacement');
		$this->assertEquals([30, Cultivation::PLANTING, 30, 30], $this->getStart($eCultivationTo), 'la série rejointe commence en semaine 30 avant le déplacement');

		$this->move($eTask, $eCultivationTo);

		$this->assertEquals([20, Cultivation::SOWING, 20, 20], $this->getStart($eCultivationFrom), 'la série quittée commence au semis qui lui reste');
		$this->assertEquals([14, Cultivation::PLANTING, 14, 30], $this->getStart($eCultivationTo), 'la série rejointe commence à la plantation arrivée');

	}

	/** La seule plantation part : la série quittée n'a plus de départ et ne tient plus de planche. */
	public function testTheLeftSeriesLosesItsStart(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();

		$eCultivationFrom = $this->createCultivation($this->createSeries('Série vidée'), $ePlant);
		$eCultivationTo = $this->createCultivation($this->createSeries('Série neuve'), $ePlant);
		$eCultivationNeighbour = $this->createCultivation($this->createSeries('Série voisine'), $ePlant);

		$eTask = $this->createTask($eCultivationFrom, ACTION_PLANTATION, Task::DONE, $this->getWeek(14));
		$this->createTask($eCultivationNeighbour, ACTION_PLANTATION, Task::TODO, $this->getWeek(16));

		$this->move($eTask, $eCultivationTo);

		$this->assertEquals([NULL, NULL, NULL, NULL], $this->getStart($eCultivationFrom), 'la série quittée n\'a plus de départ');
		$this->assertEquals([14, Cultivation::PLANTING, 14, 14], $this->getStart($eCultivationTo), 'la série rejointe commence à la plantation faite');
		$this->assertEquals([16, Cultivation::PLANTING, 16, 16], $this->getStart($eCultivationNeighbour), 'une troisième série ne bouge pas');

	}

	/** D'une espèce à l'autre de la même série, puis à la série entière : chaque culture suit. */
	public function testTheCulturesOfOneSeriesFollowTheMove(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSeries = $this->createSeries('Série à deux espèces');

		$eCultivationFrom = $this->createCultivation($eSeries, $this->createPlant());
		$eCultivationTo = $this->createCultivation($eSeries, $this->createPlant());

		$eTask = $this->createTask($eCultivationFrom, ACTION_PLANTATION, Task::TODO, $this->getWeek(14));

		$this->assertEquals([14, NULL], [$this->getStart($eCultivationFrom)[0], $this->getStart($eCultivationTo)[0]], 'la première espèce seule a un départ');

		$this->move($eTask, $eCultivationTo);

		$this->assertEquals([NULL, 14], [$this->getStart($eCultivationFrom)[0], $this->getStart($eCultivationTo)[0]], 'le départ passe à la seconde espèce');

		$this->move($eTask, new Cultivation());

		$this->assertEquals([14, 14], [$this->getStart($eCultivationFrom)[0], $this->getStart($eCultivationTo)[0]], 'une plantation partagée donne son départ aux deux espèces');

	}

	/** La liste des séries à rejoindre dit leur départ, et le nom seul d'une série qui n'en a pas. */
	public function testTheListNamesASeriesWithoutStart(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();

		$eCultivationFrom = $this->createCultivation($this->createSeries('Série plantée'), $ePlant);
		$this->createCultivation($this->createSeries('Série sans départ'), $ePlant);

		$eTask = $this->createTask($eCultivationFrom, ACTION_PLANTATION, Task::TODO, $this->getWeek(14));

		$action = $this->executePage('series/task:updateCultivation', ['structure' => $this->eStructure['id'], 'id' => $eTask['id']], 'GET');

		if($this->assertTrue($action instanceof \ViewAction, 'le formulaire s\'ouvre, '.get_class($action)) === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.new TaskUi()->updateCultivation($data->e, $data->cCultivation)->body.'</body>', LIBXML_NOERROR);

		$options = array_map(fn($node) => trim($node->textContent), iterator_to_array($document->querySelectorAll('select[name="cultivation"] option')));

		$this->assertEquals(['Série plantée / Plantation s14', 'Série sans départ'], $options, 'une série par ligne, avec son départ quand elle en a un');

	}

	private function requireActions(): bool {

		return (
			$this->assertDecorPresent($this->requireAction(ACTION_PLANTATION), 'l\'action plantation de la structure du décor') and
			$this->assertDecorPresent($this->requireAction(ACTION_SEMIS_DIRECT), 'l\'action semis direct de la structure du décor')
		);

	}

	private function getWeek(int $number): string {
		return $this->getSeason().'-W'.$number;
	}

	/** « Changer de série » par sa page, comme le formulaire l'envoie. */
	private function move(Task $eTask, Cultivation $eCultivation): void {

		$action = $this->executePage('series/task:doUpdateCultivation', [
			'structure' => $this->eStructure['id'],
			'id' => $eTask['id'],
			'cultivation' => $eCultivation->empty() ? '' : $eCultivation['id'],
		], 'POST');

		$this->assertTrue($action instanceof \ViewAction, 'le déplacement est enregistré, '.get_class($action));

	}

	/** Le départ de la culture et le temps en planche de sa série, relus en base. */
	private function getStart(Cultivation $eCultivation): array {

		$e = Cultivation::model()
			->select(['startWeek', 'startAction', 'series' => ['bedStartCalculated', 'bedStopCalculated']])
			->whereId($eCultivation['id'])
			->get();

		return [$e['startWeek'], $e['startAction'], $e['series']['bedStartCalculated'], $e['series']['bedStopCalculated']];

	}

}

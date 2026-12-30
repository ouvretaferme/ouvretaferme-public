<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les itinéraires techniques éteints : chaque page et chaque route du produit les refuse, les écrans qui y mènent les
 * taisent, et rien n'est perdu. L'API et les effets internes (la pérenne continuée) ne dépendent pas du réglage.
 *
 * Lancement : dev/test package=sequence file=SequenceDisabled
 */
class SequenceDisabledTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline($this->getAdmin());
		\structure\MemberLib::clearCache();

		$this->setSequence(TRUE);

	}

	private function setSequence(bool $value): void {

		\structure\FeatureLib::updateFeature($this->eStructure, 'sequence', $value);
		\structure\FeatureLib::forget($this->eStructure);

	}

	private function replay(string $method, string $route, array $input): \Throwable {

		$thrown = $this->replayPage($route, NULL, $method, \user\ConnectionLib::getOnline(), $input);

		\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);

		return $thrown;

	}

	/** Les données que la page passe à sa vue. */
	private function read(string $method, string $route, array $input): \stdClass {

		$thrown = $this->replay($method, $route, $input);

		$this->assertEquals(\ViewAction::class, get_class($thrown), $route.' ne s\'affiche pas');

		return ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown) : new \stdClass();

	}

	/** Un itinéraire du décor, et une série annuelle qui en vient. */
	private function createLinked(): array {

		$eSequence = $this->createSequence(2, 'Itinéraire masqué du décor');

		$eSeries = $this->createSeries();
		\series\Series::model()->update($eSeries, ['sequence' => $eSequence]);

		return [$eSequence, $eSeries];

	}

	public function testEveryRouteIsRefused(): void {

		[$eSequence, $eSeries] = $this->createLinked();

		$structure = $this->eStructure['id'];
		$cCrop = $this->getCrops($eSequence);
		$eFlow = $this->createFlow($eSequence, $cCrop->first());
		$season = $this->getSeason();

		$routes = [
			['GET', 'ferme/'.$structure.'/itineraires', [], \ViewAction::class],
			['GET', 'ferme/'.$structure.'/itineraire/'.$eSequence['id'], [], \ViewAction::class],
			['GET', 'sequence/sequence:create', ['structure' => $structure], \ViewAction::class],
			['GET', 'sequence/sequence:update', ['structure' => $structure, 'id' => $eSequence['id']], \ViewAction::class],
			['POST', 'sequence/sequence:query', ['structure' => $structure, 'query' => 'Itinéraire'], \ViewAction::class],
			['GET', 'sequence/flow:create', ['structure' => $structure, 'sequence' => $eSequence['id']], \ViewAction::class],
			['GET', 'sequence/flow:update', ['structure' => $structure, 'id' => $eFlow['id']], \ViewAction::class],
			['POST', 'sequence/flow:getFields', ['structure' => $structure, 'action' => $this->getAction(ACTION_PLANTATION)['id'], 'sequence' => $eSequence['id']], \ViewAction::class],
			['GET', 'sequence/flow:incrementWeekCollection', ['structure' => $structure, 'ids' => [$eFlow['id']]], \ViewAction::class],
			['GET', 'series/series:createFromSequence', ['structure' => $structure, 'season' => $season, 'sequence' => $eSequence['id']], \ViewAction::class],
			['POST', 'series/series:getTasksFromSequence', ['structure' => $structure, 'season' => $season, 'sequence' => $eSequence['id']], \ViewAction::class],
			['GET', 'series/series:createSequence', ['structure' => $structure, 'id' => $eSeries['id']], \ViewAction::class],
			// En dernier : la culture est supprimée
			['POST', 'sequence/crop:doDelete', ['structure' => $structure, 'id' => $cCrop->last()['id']], \ReloadAction::class],
		];

		$this->setSequence(FALSE);

		foreach($routes as [$method, $route, $input]) {
			$this->assertEquals(\NotExpectedAction::class, get_class($this->replay($method, $route, $input)), 'éteint, '.$route.' répond');
		}

		$this->setSequence(TRUE);

		foreach($routes as [$method, $route, $input, $action]) {
			$this->assertEquals($action, get_class($this->replay($method, $route, $input)), 'allumé, '.$route.' est refusé');
		}

	}

	private function assertScreens(bool $on, Sequence $eSequence, \series\Series $eSeries): void {

		$label = $on ? 'allumé' : 'éteint';
		$structure = $this->eStructure['id'];

		$data = $this->read('GET', 'ferme/'.$structure.'/serie/'.$eSeries['id'], []);
		$h = new \series\SeriesUi()->getRecord($data->e);

		$this->assertEquals($on, str_contains($h, SequenceUi::url($eSequence).'"'), $label.', la fiche de la série et son lien vers l\'itinéraire');
		$this->assertEquals($on, str_contains($h, 'series/series:createSequence?'), $label.', la fiche de la série et le geste qui crée un itinéraire');

		$ePlant = $this->getCrops($eSequence)->first()['plant'];
		$data = $this->read('GET', 'ferme/'.$structure.'/espece/'.$ePlant['id'], []);
		$this->assertEquals($on, $data->ccCrop->notEmpty(), $label.', les itinéraires de la fiche espèce');

		$data = $this->read('POST', 'series/series:queryCreate', ['structure' => $structure, 'season' => $this->getSeason(), 'query' => 'Itinéraire masqué']);
		$this->assertEquals($on, $data->ccCrop->notEmpty(), $label.', les itinéraires proposés à la création d\'une série');

		$h = new \series\SeriesUi()->createFrom(\structure\StructureLib::getById($structure), $this->getSeason())->body;
		$this->assertEquals($on, str_contains($h, 'itinéraire'), $label.', le champ de « Ajouter une série » parle des itinéraires');

		$this->assertEquals($on, in_array('sequence', \structure\MenuLib::getCategories(\structure\StructureLib::getById($structure), 'cultivation'), TRUE), $label.', l\'entrée du menu');

	}

	public function testTheScreensHideThemAndGiveThemBack(): void {

		[$eSequence, $eSeries] = $this->createLinked();

		$this->assertScreens(TRUE, $eSequence, $eSeries);

		$this->setSequence(FALSE);
		$this->assertScreens(FALSE, $eSequence, $eSeries);

		$this->setSequence(TRUE);
		$this->assertScreens(TRUE, $eSequence, $eSeries);

		$this->assertEquals($eSequence['id'], \series\SeriesLib::getById($eSeries['id'])['sequence']['id'] ?? NULL, 'la série a perdu son itinéraire');

	}

	public function testTheApiStaysOpen(): void {

		$eSequence = $this->createSequence(1);
		$ePlant = $this->createPlant();

		$this->setSequence(FALSE);

		$response = $this->callApi('GET', 'sequence/{id}', get: ['id' => $eSequence['id']]);
		$this->assertEquals(200, $response['status'], 'la lecture par l\'API est refusée');

		$response = $this->callApi('POST', 'sequence', body: [
			'name' => 'Itinéraire de l\'API du décor',
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BED,
			'bedWidth' => 80,
			'alleyWidth' => 40,
			'plantsList' => [$ePlant['id']],
		]);
		$this->assertEquals(201, $response['status'], 'la création par l\'API est refusée : '.json_encode($response['body']));

		\structure\FeatureLib::forget($this->eStructure);
		$this->assertFalse($this->eStructure->conf(\structure\Feature::class)['sequence'], 'l\'API a rallumé les itinéraires');

	}

	public function testAContinuedPerennialKeepsItsInterventions(): void {

		$eSequence = $this->createSequence(1);
		Sequence::model()->update($eSequence, ['cycle' => Sequence::PERENNIAL, 'perennialLifetime' => 5]);

		$eCrop = $this->getCrops($eSequence)->first();
		$eFlow = $this->createFlow($eSequence, $eCrop);
		Flow::model()->update($eFlow, ['seasonOnly' => 2]);

		$eSeries = $this->createSeriesPerennial();
		\series\Series::model()->update($eSeries, ['sequence' => $eSequence]);

		$eCultivation = $this->createCultivation($eSeries, $eCrop['plant']);
		\series\Cultivation::model()->update($eCultivation, ['sequence' => $eSequence, 'crop' => $eCrop]);

		$this->setSequence(FALSE);

		$eSeriesNew = \series\SeriesLib::updatePerennialContinued(\series\SeriesLib::getById($eSeries['id']));

		$this->assertTrue($eSeriesNew->notEmpty(), 'la pérenne n\'est pas continuée');
		$this->assertEquals(1, \series\Task::model()->whereSeries($eSeriesNew)->count(), 'l\'intervention de la deuxième année est perdue');

	}

	public function testARefusalToDeleteDoesNotNameAHiddenScreen(): void {

		$eSequence = $this->createSequence(1);
		$ePlant = \plant\PlantLib::getById($this->getCrops($eSequence)->first()['plant']['id']);
		$eVariety = $this->createVariety($ePlant);
		$this->createSliceCrop($this->getCrops($eSequence)->first(), $eVariety);

		// Un second itinéraire : une variété retient aussi son espèce, qui rendrait un autre refus
		$ePlantAlone = \plant\PlantLib::getById($this->getCrops($this->createSequence(1))->first()['plant']['id']);

		foreach([FALSE => 'deleteUsedSequenceDisabled', TRUE => 'deleteUsedSequence'] as $on => $code) {

			$this->setSequence((bool)$on);

			$fw = new \FailWatch();

			\plant\VarietyLib::delete($eVariety);
			\plant\PlantLib::delete($ePlantAlone);

			$this->assertEquals(['Variety::'.$code, 'Plant::'.$code], array_column($fw->get(), 1), 'le code du refus');

		}

		$this->assertFalse(str_contains(\plant\AlertUi::getError('Variety::deleteUsedSequenceDisabled'), 'Retirez'), 'le refus demande un geste dans un écran masqué');

	}

}
?>

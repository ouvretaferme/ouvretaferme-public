<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le nom d'une intervention est saisi par la structure et choisi par toute l'équipe dans le formulaire d'une étape
 * d'itinéraire : il y sort échappé, à la création comme à la modification. `FormUi::radios()` écrit un libellé tel
 * quel, c'est le champ qui l'échappe (`FlowUi::p()`, `TaskUi::p()`).
 *
 * Lancement : dev/test package=sequence file=FlowActionEscape
 */
class FlowActionEscapeTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const NAME = 'Zz<img src=x onerror=alert(1)>';

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	public function testCreateFormEscapesTheName(): void {

		$this->createAction();

		$data = $this->open('create', ['sequence' => $this->getSequence()['id']]);

		$this->assertEscaped(new FlowUi()->create($data->e, $data->cAction, $data->cFlowImplantation));

	}

	public function testUpdateFormEscapesTheName(): void {

		$this->createAction();

		$response = $this->callApi('POST', 'sequenceFlow', body: [
			'sequence' => $this->getSequence()['id'],
			'crop' => $this->getCrops($this->getSequence())->first()['id'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'fertilizer' => NULL,
			'weekOnly' => 8,
			'yearOnly' => 0
		] + array_fill_keys(['weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency', 'seasonOnly', 'seasonStart', 'seasonStop'], NULL));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$data = $this->open('update', ['id' => $response['body']['id']]);

		$this->assertEscaped(new FlowUi()->update($data->eSequence, $data->e, $data->cAction, $data->cFlowImplantation));

	}

	/** L'écran d'une tâche remplace ce champ par une recherche : le champ se rend ici tel que `TaskUi::p()` le déclare. */
	public function testTaskFieldEscapesTheName(): void {

		$eAction = $this->createAction();

		$html = new \util\FormUi()->dynamicField(new \series\Task([
			'action' => new \work\Action(),
			'cAction' => new \Collection([$eAction])
		]), 'action');

		$this->assertName($html);

	}

	private function createAction(): \work\Action {

		$eAction = new \work\Action([
			'structure' => $this->eStructure,
			'name' => self::NAME,
			'color' => '#3a5aa0',
			'categories' => [$this->getCategoryCulture()['id']]
		]);

		\work\ActionLib::create($eAction);

		return $eAction;

	}

	private function open(string $name, array $input): \stdClass {

		$thrown = $this->replayPage('sequence/flow', $name, 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), $input + ['structure' => $this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page '.$name.' ne s\'ouvre pas : '.get_class($thrown));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	private function assertEscaped(\Panel $panel): void {
		$this->assertName($panel->body);
	}

	private function assertName(string $html): void {

		$this->assertTrue(str_contains($html, encode(self::NAME)), 'témoin : l\'intervention n\'est pas proposée');
		$this->assertFalse(str_contains($html, self::NAME), 'le nom de l\'intervention sort en balise');

	}

}
?>

<?php
namespace work;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Supprimer une action emporte ses méthodes. Restées sans leur action, elles ne se voyaient plus nulle part et arrêtaient
 * l'archive des données de la ferme, qui ne sait pas où ranger une méthode dont l'action n'existe plus.
 *
 * Lancement : dev/test package=work file=ActionDelete
 */
class ActionDeleteTest extends WorkFixtureTest {

	use \structure\PageReplayFixture;

	private function deleteByPage(Action $eAction): \Throwable {

		return $this->replayPage('work/action', 'doDelete', 'POST', $this->getAdmin(), [
			'structure' => $this->eStructure['id'],
			'id' => $eAction['id'],
		]);

	}

	private function getMethods(Action $eAction): array {

		return Method::model()
			->whereStructure($this->eStructure)
			->whereAction($eAction)
			->sort(['id' => SORT_ASC])
			->getColumn('id');

	}

	public function testMethodsLeaveWithTheirAction(): void {

		if(
			$this->requireCategory(CATEGORIE_PRODUCTION) === FALSE or
			$this->assertDecorPresent($this->getAdmin()->notEmpty(), 'l\'administrateur du décor') === FALSE
		) {
			return;
		}

		$eActionKept = $this->createAction();
		$eMethodKept = $this->createMethod($eActionKept);

		$eActionDeleted = $this->createAction();
		$eMethodFirst = $this->createMethod($eActionDeleted);
		$eMethodSecond = $this->createMethod($eActionDeleted);

		$eTool = $this->createTool();
		Tool::model()->update($eTool, ['action' => $eActionDeleted]);

		$this->assertEquals([$eMethodFirst['id'], $eMethodSecond['id']], $this->getMethods($eActionDeleted), 'l\'action porte ses deux méthodes');

		$thrown = $this->deleteByPage($eActionDeleted);

		$this->assertTrue($thrown instanceof \ViewAction, 'la suppression est refusée : '.$this->describeThrown($thrown));
		$this->assertFalse(Action::model()->whereId($eActionDeleted)->exists(), 'l\'action est supprimée');
		$this->assertEquals([], $this->getMethods($eActionDeleted), 'ses méthodes partent avec elle');
		$this->assertEquals([$eMethodKept['id']], $this->getMethods($eActionKept), 'celles d\'une autre action restent');
		$this->assertTrue(Tool::model()->select('action')->whereId($eTool)->get()['action']->empty(), 'le matériel reste, sans action');

	}

	/** Une action qui sert ne se supprime pas, et garde ses méthodes. */
	public function testAUsedActionKeepsItsMethods(): void {

		if(
			$this->requireCategory(CATEGORIE_PRODUCTION) === FALSE or
			$this->assertDecorPresent($this->getAdmin()->notEmpty(), 'l\'administrateur du décor') === FALSE
		) {
			return;
		}

		$eAction = $this->createAction();
		$eMethod = $this->createMethod($eAction);

		// Écrite sans TaskLib : une intervention n'a besoin ici que de citer l'action
		$eTask = new \series\Task([
			'structure' => $this->eStructure,
			'action' => $eAction,
			'category' => $this->getCategory(CATEGORIE_PRODUCTION),
			'methods' => [$eMethod['id']],
			'tools' => [],
			'products' => [],
			'plannedUsers' => [],
			'status' => \series\Task::TODO,
			'createdBy' => $this->getAdmin(),
		]);

		\series\Task::model()->insert($eTask);

		$thrown = $this->deleteByPage($eAction);

		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), 'deleteUsed'), 'le refus : '.$this->describeThrown($thrown));
		$this->assertTrue(Action::model()->whereId($eAction)->exists(), 'l\'action reste');
		$this->assertEquals([$eMethod['id']], $this->getMethods($eAction), 'sa méthode aussi');

	}

}
?>

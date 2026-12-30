<?php
namespace work;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un matériel noté sur une intervention se garde une fois supprimé, avec son nom, que la base n'admet qu'une fois parmi les
 * supprimés. Supprimer un second matériel du même nom, recréé depuis, se refuse en disant quoi faire, au lieu d'une erreur.
 *
 * Lancement : dev/test package=work file=ToolDeletedTwice
 */
class ToolDeletedTwiceTest extends WorkFixtureTest {

	use \structure\PageReplayFixture;

	public function testTheSecondHomonymIsRefusedWithItsReason(): void {

		$eToolFirst = $this->createUsedTool();

		$this->assertTrue($this->delete($eToolFirst) instanceof \ViewAction, 'témoin : le premier se supprime');
		$this->assertEquals(Tool::DELETED, $this->getStatus($eToolFirst), 'témoin : il est gardé, supprimé');

		$eToolSecond = $this->createUsedTool($eToolFirst['name']);

		$action = $this->delete($eToolSecond);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Tool::deletedDuplicate'), 'le second se refuse ('.$this->describeThrown($action).')');
		$this->assertEquals(Tool::ACTIVE, $this->getStatus($eToolSecond), 'et reste actif');

		Tool::model()->update($eToolSecond, ['name' => $eToolFirst['name'].' bis']);

		$this->assertTrue($this->delete($eToolSecond) instanceof \ViewAction, 'renommé, il se supprime');
		$this->assertEquals(Tool::DELETED, $this->getStatus($eToolSecond));

	}

	/** Un matériel noté sur une intervention, que la suppression garde. */
	private function createUsedTool(?string $name = NULL): Tool {

		$eTool = $this->createTool();

		if($name !== NULL) {
			Tool::model()->update($eTool, ['name' => $name]);
		}

		$eTool = ToolLib::getById($eTool['id']);

		// Par le modèle : seul compte le matériel que l'intervention cite, la suite d'une création d'intervention n'est pas en cause
		$eTask = new \series\Task([
			'structure' => $this->eStructure,
			'action' => $this->getActionFree(),
			'category' => $this->getCategory(CATEGORIE_CULTURE),
			'tools' => [$eTool['id']],
			'plannedWeek' => '2026-W52',
			'status' => \series\Task::TODO,
			'createdBy' => \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR),
		]);

		\series\Task::model()->insert($eTask);

		return $eTool;

	}

	private function delete(Tool $eTool): \Throwable {
		return $this->replayPage('work/tool', 'doDelete', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), ['id' => (string)$eTool['id'], 'structure' => (string)$this->eStructure['id']]);
	}

	private function getStatus(Tool $eTool): string {
		return Tool::model()->whereId($eTool)->getValue('status');
	}

}
?>

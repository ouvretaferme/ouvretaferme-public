<?php
namespace work;

/**
 * La bascule de statut d'un matériel (`work/tool:doUpdateStatus`) ne mène qu'à actif ou inactif : un matériel ne
 * devient supprimé que par `ToolLib::delete()`, qui oublie son équipement, et ne se ranime pas d'une liste restée ouverte.
 *
 * Lancement : dev/test package=work file=ToolStatusPosted
 */
class ToolStatusPostedTest extends WorkFixtureTest {

	public function testDeletedIsRefused(): void {

		$eTool = $this->createTool();

		$fw = new \FailWatch();
		$eTool->build(['status'], ['status' => Tool::DELETED], new \PropertyList('update'));
		$this->assertTrue($fw->has('Tool::status.check'), 'le statut supprimé posté à la main est accepté : '.json_encode($fw->get()));

		$fw = new \FailWatch();
		$eTool->build(['status'], ['status' => Tool::INACTIVE], new \PropertyList('update'));
		$this->assertTrue($fw->ok(), 'la bascule vers inactif est refusée : '.json_encode($fw->get()));

	}

	public function testDeletedToolStaysDeleted(): void {

		$eTool = $this->createTool();
		$this->assertTrue($eTool->acceptUpdate(), 'un matériel actif se modifie');

		$eTool['status'] = Tool::DELETED;
		$this->assertFalse($eTool->acceptUpdate(), 'un matériel supprimé ne se modifie plus');

	}

}
?>

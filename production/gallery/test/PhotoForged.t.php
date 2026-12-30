<?php
namespace gallery;

/**
 * Un envoi construit à la main peut poster une série et une intervention que le formulaire ne poste
 * jamais ensemble : la série refusée n'est pas posée, et l'intervention se juge sans elle, refusée à
 * son tour au lieu de lever.
 *
 * Aucune écriture : les identifiants n'existent pas. Séries et interventions vivent dans la base de F1.
 *
 * Lancement : dev/test package=gallery file=PhotoForged
 */
class PhotoForgedTest extends \Test {

	const ABSENT = 2099999999;

	public function testRefusedSeriesLeavesTaskRefusedNotThrown(): void {

		$eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(\structure\FixtureLib::F1)
			->get();

		if($this->assertDecorPresent($eStructure->notEmpty(), 'F1') === FALSE) {
			return;
		}

		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

		$ePhoto = new Photo(['hash' => 'zztestforgedhash0001']);

		$fw = new \FailWatch();
		$ePhoto->build(['series', 'task'], ['series' => self::ABSENT, 'task' => self::ABSENT]);

		$this->assertEquals(['Photo::series.check', 'Photo::task.check'], array_column($fw->get(), 1), 'la série et l\'intervention se refusent');

	}

}
?>

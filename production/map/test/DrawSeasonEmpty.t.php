<?php
namespace map;

/**
 * La saison d'un trait de la console se refuse vide, comme une saison hors du plan, au lieu de lever sur l'étape typée :
 * un champ vidé arrive NULL, que le cast laisse passer.
 *
 * Lancement : dev/test package=map file=DrawSeasonEmpty
 */
class DrawSeasonEmptyTest extends \Test {

	public function testEmptySeasonIsRefused(): void {

		$eDraw = new Draw(['structure' => \structure\StructureLib::getById(\structure\FixtureLib::F1)]);

		$fw = new \FailWatch();

		try {
			$eDraw->build(['season'], ['season' => '']);
		} catch(\TypeError $e) {
			$this->assertFail('une saison vide lève une erreur de type : '.$e->getMessage());
			return;
		}

		$this->assertFalse($fw->ok(), 'une saison vide se refuse');

	}

}
?>

<?php
namespace series;

/**
 * Le nom d'un jardin, écrit par la structure, s'affiche en texte dans le message qui suit un échange de jardins.
 *
 * `gardenChairs.p.php` passe au message les noms tels qu'ils sont en base.
 *
 * Lancement : dev/test package=series file=GardenNameEscape
 */
class GardenNameEscapeTest extends \Test {

	const GARDEN = 'Nord<img src=x onerror=zz(1)>';

	public function testGardenNameIsEscaped(): void {

		foreach([
			[self::GARDEN, 'Sud', 'Est'],
			['Est', 'Sud', self::GARDEN],
		] as $names) {

			$message = AlertUi::getSuccess('Place::plotsMoved', $names);

			$this->assertTrue(str_contains($message, encode(self::GARDEN)), 'le jardin est cité en texte : '.$message);
			$this->assertTrue(str_contains($message, 'Sud') and str_contains($message, 'Est'), 'les autres jardins sont cités : '.$message);
			$this->assertFalse(str_contains($message, '<img'), 'le nom du jardin ne devient pas une balise');

		}

	}

}
?>

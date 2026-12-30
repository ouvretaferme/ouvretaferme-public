<?php
namespace util;

/**
 * Une marque en pleine couleur (`ColorUi::getSolidStyle()`) garde la couleur choisie tant qu'elle porte son texte, et
 * s'assombrit sinon. Une couleur claire prend une encre foncée. Une valeur qui n'est pas une couleur n'écrit rien dans
 * l'attribut style.
 *
 * Lancement : dev/test package=util file=ColorSolid
 */
class ColorSolidTest extends \Test {

	public function testAColorThatCarriesItsInkIsKept(): void {

		$this->assertEquals(['#7E1661', 'white'], $this->read('#7e1661'), 'une couleur foncée, sous le blanc');
		$this->assertEquals(['#767676', 'white'], $this->read('#767676'), 'la plus claire qui porte encore le blanc');
		$this->assertEquals(['#FFEB3B', '#1A1A1A'], $this->read('#FFEB3B'), 'une couleur claire, sous l\'encre foncée');

	}

	public function testAMediumColorIsDarkenedUntilItCarriesWhite(): void {

		foreach(['#777777', '#708090', '#E67E22', '#008E00'] as $color) {

			[$background, $ink] = $this->read($color);

			$this->assertEquals('white', $ink, $color.' : l\'encre est blanche');
			$this->assertTrue($background !== $color, $color.' : le fond change ('.$background.')');

			$contrast = ColorUi::getContrast($background, FALSE);

			$this->assertTrue(($contrast >= 4.5 and $contrast < 4.8), $color.' : assombri jusqu\'au seuil, et pas au-delà ('.round($contrast, 2).')');

		}

	}

	/** Le partage est à 0,4 de luminance : #A9A9A9 est à 0,397, #AAAAAA à 0,402. */
	public function testTheSharingPoint(): void {

		$this->assertEquals('white', $this->read('#A9A9A9')[1], 'juste sous le partage');
		$this->assertEquals(['#AAAAAA', '#1A1A1A'], $this->read('#AAAAAA'), 'juste au-dessus');

	}

	public function testOnlyAColorOrATokenIsWritten(): void {

		$this->assertEquals('--badge-solid: var(--secondary); --badge-solid-ink: white', ColorUi::getSolidStyle('var(--secondary)'), 'témoin : la couleur par défaut est un jeton');

		foreach(['', 'red', '#FFF', '#7E1661; position: fixed', "#7E1661\n", 'var(--secondary); position: fixed', 'red; position: fixed'] as $value) {
			$this->assertEquals('', ColorUi::getSolidStyle($value), json_encode($value).' n\'écrit rien');
		}

	}

	private function read(string $color): array {

		if(preg_match('/^--badge-solid: (#[0-9A-F]{6}); --badge-solid-ink: (white|#1A1A1A)\z/', ColorUi::getSolidStyle($color), $match) === 0) {
			return ['', ''];
		}

		return [$match[1], $match[2]];

	}

}
?>

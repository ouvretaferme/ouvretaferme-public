<?php
namespace quotation;

/**
 * Le nom d'une unité, écrit par la structure, s'affiche en texte dans le refus de rattacher un produit à une cotation.
 *
 * Lancement : dev/test package=quotation file=UnitRefusalEscape
 */
class UnitRefusalEscapeTest extends \Test {

	const UNIT = 'caisse<img src=x onerror=zz(1)>';

	public function testUnitNameIsEscaped(): void {

		foreach([
			['product' => self::UNIT, 'quotation' => 'kg'],
			['product' => 'kg', 'quotation' => self::UNIT],
		] as $units) {

			$fw = new \FailWatch();
			$message = $fw->getMessage('quotation', 'Product::unit.check', $units);

			$this->assertTrue(str_contains($message, encode(self::UNIT)), 'l\'unité est citée en texte : '.$message);
			$this->assertTrue(str_contains($message, 'kg'), 'l\'autre unité est citée : '.$message);
			$this->assertFalse(str_contains($message, '<img'), 'l\'unité ne devient pas une balise');

		}

	}

	/** Un produit sans unité la dit inconnue. */
	public function testMissingUnitIsNamed(): void {

		$fw = new \FailWatch();
		$message = $fw->getMessage('quotation', 'Product::unit.check', ['product' => NULL, 'quotation' => 'kg']);

		$this->assertTrue(str_contains($message, '(inconnue)'), $message);

	}

}
?>

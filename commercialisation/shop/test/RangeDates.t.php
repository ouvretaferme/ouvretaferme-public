<?php
namespace shop;

/**
 * Les ventes en cours sur lesquelles activer un catalogue (`RangeUi::p('datesList')`) : une vente en continu n'a pas de
 * jour de livraison, et se propose comme les autres.
 *
 * Lancement : dev/test package=shop file=RangeDates
 */
class RangeDatesTest extends \Test {

	public function testContinuousSaleIsOffered(): void {

		$field = RangeUi::p('datesList')->field;

		$html = $field(new \util\FormUi(), new Range([
			'cDateAvailable' => new \Collection([
				new Date(['id' => 1, 'deliveryDate' => NULL]),
				new Date(['id' => 2, 'deliveryDate' => '2026-12-28']),
			])
		]));

		$this->assertTrue(str_contains($html, 'En continu'), 'la vente en continu est proposée');
		$this->assertTrue(str_contains($html, '28/12/2026'), 'la livraison datée garde son jour');

	}

}
?>

<?php
namespace quotation;

/**
 * L'âge d'un prix relevé, en jours pleins, que lisent l'écran d'une structure et le calcul des prix de référence. Le
 * passage à l'heure d'été ôte une heure à l'écart et celui à l'heure d'hiver en ajoute une : le jour ne change pas.
 *
 * Lancement : dev/test package=quotation file=SuggestionAge
 */
class SuggestionAgeTest extends \Test {

	public function testTheAgeIsInWholeDays(): void {

		$this->assertEquals(14, SuggestionLib::getDays('2026-03-20 14:30:00', '2026-04-03'), 'à travers le passage à l\'heure d\'été');
		$this->assertEquals(14, SuggestionLib::getDays('2026-10-20 08:00:00', '2026-11-03'), 'à travers le passage à l\'heure d\'hiver');
		$this->assertEquals(14, SuggestionLib::getDays('2026-06-01', '2026-06-15'), 'sans changement d\'heure');
		$this->assertEquals(0, SuggestionLib::getDays('2026-06-15 23:00:00', '2026-06-15'), 'le jour même');
		$this->assertEquals(0, SuggestionLib::getDays('2026-06-20', '2026-06-15'), 'jamais négatif');

	}

}
?>

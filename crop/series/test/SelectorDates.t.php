<?php
namespace series;

/**
 * La semaine d'implantation que lit le sélecteur d'une série. `startWeek` vaut semaine + (année - saison) * 100 : une
 * culture plantée deux ans avant sa saison porte un nombre sous -100, qui s'affichait « s-62 ».
 *
 * Lancement : dev/test package=series file=SelectorDates
 */
class SelectorDatesTest extends \Test {

	public function testTheWeekIsReadWhateverTheYear(): void {

		$getDates = new \ReflectionMethod(SeriesUi::class, 'getSelectorDates');

		foreach([
			12 => 's12',
			-48 => 's52',
			-162 => 's38',
			-295 => 's5',
			105 => 's5',
			238 => 's38',
		] as $startWeek => $expected) {

			$html = $getDates->invoke(NULL, new Cultivation([
				'startWeek' => $startWeek,
				'startAction' => Cultivation::PLANTING,
				'harvestWeeksExpected' => NULL,
				'harvestWeeks' => NULL,
			]), new Series([
				'season' => 2026,
				'mode' => NULL,
				'bedWidth' => NULL,
			]));

			$this->assertTrue(preg_match('/(^|\s)'.$expected.'($|\s)/', strip_tags($html)) === 1, $startWeek.' : '.$html);

		}

	}

}
?>

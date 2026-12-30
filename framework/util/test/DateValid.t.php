<?php
namespace util;

/**
 * `DateLib::isValid()` garde les dates que le type de leur colonne ne juge pas, dans une colonne de texte par exemple :
 * ce qu'elle laisse passer s'enregistre tel quel.
 *
 * Lancement : dev/test package=util file=DateValid
 */
class DateValidTest extends \Test {

	public function testADateOfTheCalendarIsValid(): void {

		foreach(['2026-03-15', '2024-02-29', '1999-12-31'] as $date) {
			$this->assertTrue(DateLib::isValid($date), $date);
		}

	}

	public function testADateOutsideTheCalendarIsRefused(): void {

		foreach(['2026-02-29', '2026-02-30', '2026-04-31', '2026-13-01', '2026-00-10', '2026-03-00', '0000-00-00'] as $date) {
			$this->assertFalse(DateLib::isValid($date), $date);
		}

	}

	public function testADateWrittenOtherwiseIsRefused(): void {

		$dates = [
			'suivie de lettres' => '2026-03-15abc',
			'suivie d\'une heure' => '2026-03-15 10:00:00',
			'suivie d\'un retour à la ligne' => "2026-03-15\n",
			'précédée d\'un espace' => ' 2026-03-15',
			'précédée d\'une autre date' => '2026-03-152026-03-15',
			'à un chiffre de moins' => '2026-03-1',
			'à d\'autres séparateurs' => '2026/03/15',
			'sans séparateur' => '20260315',
			'jour en tête' => '15-03-2026',
			'vide' => '',
		];

		foreach($dates as $label => $date) {
			$this->assertFalse(DateLib::isValid($date), $label);
		}

	}

}
?>

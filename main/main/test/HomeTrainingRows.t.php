<?php
namespace main;

require_once \Package::getPath('learning').'/test/LearningDateFixture.t.php';

/**
 * Les jours et les heures d'une date dans les deux tuiles de l'accueil qui rangent des formations, « Se former »
 * (`HomeUi::getTrainingRows()`) et celle des réseaux du compte (`HomeUi::getNetworkCourses()`) : une date de
 * plusieurs jours les dit tous, et ne rend jamais le début du premier jour avec la fin du dernier comme une seule
 * séance. Les dates sont semées dans le réseau G3 du décor, lues comme la page les lit
 * (`TrainingLib::getHomeCourses()` puis `getHomeDates()`, `ShareLib::getHomeByUser()`), et la ligne de la date se
 * lit dans la tuile rendue. Tout s'écrit dans la transaction.
 *
 * Lancement : dev/test package=main file=HomeTrainingRows
 */
class HomeTrainingRowsTest extends \learning\LearningDateFixtureTest {

	public function setUp(): void {

		parent::setUp();

		// Un lundi : les noms des jours attendus ne dépendent pas du jour du test.
		$this->setClock('2027-03-01 12:00:00');

	}

	public function testOneDay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertSchedule('15 mars · Lundi, 09h à 17h', [
			['2027-03-15 09:00:00', '2027-03-15 17:00:00'],
		], 'un jour, avec ses heures');

	}

	public function testDaysWithTheSameHours(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertSchedule('15 mars · Lundi et mardi, 09h à 17h', [
			['2027-03-15 09:00:00', '2027-03-15 17:00:00'],
			['2027-03-16 09:00:00', '2027-03-16 17:00:00'],
		], 'deux jours, nommés tous les deux, et les heures de chacun');

	}

	public function testDaysWithOtherHours(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertSchedule('15 mars · Lundi et mardi', [
			['2027-03-15 09:00:00', '2027-03-15 17:00:00'],
			['2027-03-16 09:00:00', '2027-03-16 12:00:00'],
		], 'deux jours aux heures différentes : les jours seuls, jamais 09h du lundi à 12h du mardi');

	}

	/**
	 * @param array<array{0: string, 1: string}> $sequences début et fin de chaque séance
	 */
	private function assertSchedule(string $expected, array $sequences, string $case): void {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->writeSequences($this->createDate($eCourse, 14), $sequences);

		$cCourse = TrainingLib::getHomeCourses($this->eStructureNetwork, [$eCourse['id']]);
		$cDate = TrainingLib::getHomeDates($cCourse);

		$this->assertEquals([$eDate['id']], $cDate->getIds(), 'la date semée est la seule de la tuile');

		// Le réseau tel que `TrainingLib::getCommunity()` le rend à la page, avec sa communauté.
		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$this->assertRow($expected, new HomeUi()->getTrainingRows($eCommunity, $cDate, FALSE), $case.', dans « Se former »');

		$this->join($this->eUserReader, $this->eStructureNetwork, 'member');
		\learning\ShareLib::forgetNetworkCourses();

		$ccStructure = \structure\StructureLib::getByUser($this->eUserReader, withFeature: TRUE, index: ['type', 'id'], structures: \structure\MemberLib::getStructureIdsByUser($this->eUserReader));
		$cCourseNetwork = \learning\ShareLib::getHomeByUser($this->eUserReader, $ccStructure, new \Collection())->find(fn(\learning\Course $eCourseNetwork) => $eCourseNetwork->is($eCourse));

		$this->assertEquals([$eCourse['id']], $cCourseNetwork->getIds(), 'la formation semée est proposée au membre du réseau');
		$this->assertRow($expected, new HomeUi()->getNetworkCourses($cCourseNetwork, 1), $case.', dans la tuile de ses réseaux');

	}

	private function assertRow(string $expected, string $html, string $case): void {

		$this->assertEquals(1, preg_match_all('/<span class="util-annotation">([^<]*)<\/span>/', $html, $matches), 'une ligne de date');
		$this->assertEquals($expected, html_entity_decode($matches[1][0] ?? '', ENT_QUOTES), $case);

	}

}
?>

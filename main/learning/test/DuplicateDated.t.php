<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Ce que le panneau « Dupliquer » annonce d'une formation datée d'un réseau, et ce que la copie en
 * fait : ni ses dates ni son prix ne la suivent, le panneau le dit et n'en compte aucune. Le reste de
 * la copie est éprouvé dans `Duplicate.t.php`.
 *
 * Lancement : dev/test package=learning file=DuplicateDated
 */
class DuplicateDatedTest extends LearningDateFixtureTest {

	public function testDatesLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$this->createDate($eCourse, 5);

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters(['id' => (string)$eCourse['id'], 'paid' => '1', 'priceFunded' => '', 'price' => '350', 'fundingNote' => 'zzTest conditions']), 'la formation prend un prix');

		$data = $this->executeView('learning/course:duplicate', ['id' => (string)$eCourse['id']]);

		if($data instanceof \stdClass === FALSE) {
			$this->assertTrue(FALSE, 'le panneau s\'ouvre ('.$data.')');
			return;
		}

		$panel = new CourseUi()->duplicate($data->eCourse, $data->eCourseNew, $data->cChapter);

		$this->assertEquals('1 leçon', $panel->subTitle, 'le panneau compte la leçon que la copie emporte, pas la date');
		$this->assertTrue(str_contains($panel->body, 'Les dates, les prix et les financements ne sont pas copiés.'), 'et dit ce qui reste');

		$this->assertEquals(\RedirectAction::class, $this->executePage('learning/course:doDuplicate', ['id' => (string)$eCourse['id'], 'name' => 'zzTest copie datée'])[0], 'la copie se fait');

		$eCourseCopy = Course::model()
			->select(Course::getSelection())
			->whereCommunity($this->eStructureNetwork)
			->whereName('zzTest copie datée')
			->get();

		if($eCourseCopy->empty()) {
			$this->assertTrue(FALSE, 'la copie est écrite');
			return;
		}

		$this->assertEquals([1, 1], [Date::model()->whereCourse($eCourse)->count(), Lesson::model()->whereCourse($eCourseCopy)->count()], 'l\'original garde sa date, la copie a la leçon');
		$this->assertEquals(0, Date::model()->whereCourse($eCourseCopy)->count(), 'la copie n\'a aucune date');
		$this->assertEquals(350.0, $this->getCourse($eCourse['id'])['price'], 'l\'original garde son prix');
		$this->assertEquals([NULL, NULL], [$eCourseCopy['price'], $eCourseCopy['fundingNote']], 'la copie n\'en a pas');

	}

}
?>

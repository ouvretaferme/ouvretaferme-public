<?php
namespace learning;

require_once __DIR__.'/LearningFixture.t.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'administration suit l'appareil la nuit par le mot `night` de son gabarit (`AdminTemplate`), et l'éditeur d'une formation de
 * l'équipe, comme celui d'une leçon, reste de jour : ce qu'on y écrit se lit sur les fonds pâles que le stagiaire verra.
 *
 * Un panneau d'un éditeur ouvert par son adresse n'a ni les mots ni les feuilles de l'administration ; celui d'une page
 * d'administration, qui les a, est joué par `ThemeAdmin`, hors de la copie publique avec sa page.
 *
 * Le bilan et le parcours de création, sous le même gabarit, sont les témoins : sans eux, un mot disparu de toute
 * l'administration laisserait ce test vert.
 *
 * Lancement : dev/test package=learning file=EditionNight
 */
class EditionNightTest extends LearningFixtureTest {

	use \structure\PageReplayFixture;

	public function testEditorsStayInDaylight(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse(new \structure\Structure(), Course::DRAFT, Course::PRIVATE);
		$eLesson = $this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 10);

		$pages = [
			'formation/'.$eCourse['id'].'/bilan' => ['admin', 'night'],
			'formation/'.$eCourse['id'].'/demarrer' => ['admin', 'night'],
			'formation/'.$eCourse['id'].'/edition' => ['admin'],
			'formation/lecon/'.$eLesson['id'].'/edition' => ['admin'],
		];

		foreach($pages as $path => $expected) {
			$this->assertEquals($expected, $this->getWords($this->renderRoute($path)), $path);
		}

	}

	public function testEditorPanelsOpenedByTheirAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse(new \structure\Structure(), Course::DRAFT, Course::PRIVATE);
		$eChapter = $this->createChapter($eCourse, 'zzTest module');

		// Le témoin : la même lecture trouve les deux feuilles sur une page qui les charge, la nuit après le jour
		$this->assertEquals(['admin.css', 'admin-night.css'], $this->getSheets($this->renderRoute('formation/'.$eCourse['id'].'/bilan')), 'le bilan, sous le gabarit de l\'administration');

		$pages = [
			['learning/course', 'updateDetails', ['id' => $eCourse['id']]],
			['learning/chapter', 'update', ['id' => $eChapter['id']]],
			['learning/lesson', 'create', ['chapter' => $eChapter['id']]],
		];

		foreach($pages as [$request, $name, $get]) {

			$path = $request.':'.$name;
			$html = $this->renderAction($this->replayPage($request, $name, 'GET', $this->eUserAdmin, $get, rethrow: TRUE));

			$this->assertTrue(str_contains($html, '<body data-template="panel'), $path.' rend un panneau seul sur sa page');
			$this->assertEquals([], $this->getWords($html), $path);
			$this->assertEquals([], $this->getSheets($html), $path.', les feuilles de l\'administration');

		}

	}

	/**
	 * Celles des deux feuilles de l'administration que la page charge, dans leur ordre.
	 *
	 * @return string[]
	 */
	private function getSheets(string $html): array {

		preg_match_all('/href="[^"]*\/main\/css\/(admin(?:-night)?\.css)[?"]/', $html, $matches);

		return $matches[1];

	}

	/**
	 * Ceux des deux mots que le gabarit de la page porte.
	 *
	 * @return string[]
	 */
	private function getWords(string $html): array {

		preg_match('/<body data-template="([^"]*)"/', $html, $match);

		return array_values(array_intersect(['admin', 'night'], explode(' ', $match[1] ?? '')));

	}

}
?>

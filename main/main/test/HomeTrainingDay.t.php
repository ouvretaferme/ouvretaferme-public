<?php
namespace main;

require_once \Package::getPath('learning').'/test/LearningDateFixture.t.php';
require_once \Package::getPath('structure').'/test/PageReplayFixture.php';

/**
 * L'accueil s'ouvre sur la formation de la personne inscrite, la veille et le jour même, avec ou sans ferme
 * (décidé le 2026-12-26) : la page entière est jouée puis rendue pour chaque compte. Ce que la lecture retient
 * est éprouvé dans `main/learning/test/DateEnrollmentNear.t.php`.
 *
 * Décor : les dates de `LearningDateFixture.t.php`, dans la transaction du test.
 *
 * Non joué : la démonstration, dont `OTF_DEMO` est une constante du processus.
 *
 * Lancement : dev/test package=main file=HomeTrainingDay
 */
class HomeTrainingDayTest extends \learning\LearningDateFixtureTest {

	use \structure\PageReplayFixture;

	/**
	 * Avec une ferme, la feuille suit la salutation et précède la ferme ; sans ferme, elle précède le parcours de
	 * création, qui reste. L'avant-veille et une fois la séance finie, l'accueil est celui d'avant.
	 */
	public function testBothAccounts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$eDate = $this->createDate($eCourse, 5);

		$eUserFarm = $this->createPerson();
		$eUserAlone = $this->createUser('zztest.g335.sans-ferme@example.org');

		$this->enrollConfirmed($eDate, $eUserFarm);
		$this->enrollConfirmed($eDate, $eUserAlone);

		$course = 'href="'.\learning\CourseUi::url($eCourse).'"';

		$clocks = [
			[$this->day(3).' 23:59:59', FALSE, 'l\'avant-veille'],
			[$this->day(4).' 00:00:00', TRUE, 'la veille'],
			[$this->day(5).' 12:00:00', TRUE, 'le jour même'],
			[$this->day(5).' 23:00:01', FALSE, 'la séance finie'],
		];

		foreach([
			'avec une ferme' => [$eUserFarm, '/ferme/'.$this->eStructureFarm['id']],
			'sans ferme' => [$eUserAlone, 'producerType='],
		] as $case => [$eUser, $home]) {

			foreach($clocks as [$now, $expected, $label]) {

				$this->setClock($now);

				$html = $this->renderHome($eUser);

				$this->assertEquals($expected, str_contains($html, $course), $case.', '.$label);
				$this->assertTrue(str_contains($html, $home), $case.', '.$label.' : le reste de l\'accueil est là');

				if($expected) {
					$this->assertTrue(strpos($html, $course) < strpos($html, $home), $case.', '.$label.' : la formation d\'abord');
				}

			}

		}

	}

	/**
	 * Le lien de signature suffit à signer : il ne parait que chez la personne inscrite.
	 */
	public function testSigningLink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$this->withSigning(function() use($eCourse): void {

			$eDate = $this->createDate($eCourse, 5);
			$this->switchElectronic($eDate);

			$eUser = $this->createPerson();
			$eUserOther = $this->createPerson();
			$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

			$token = (string)$this->getLine($eDateEnrollment['id'])['signingToken'];

			$this->setClock($this->day(5).' 09:00:00');

			$this->assertTrue($token !== '' and str_contains($this->renderHome($eUser), $token), 'la personne inscrite signe depuis son accueil');
			$this->assertFalse(str_contains($this->renderHome($eUserOther), $token), 'un autre membre de la même ferme ne reçoit pas le lien');

		});

	}

	/**
	 * L'accueil du bac à sable s'arrête aux structures (`MainSetting::$homeExtrasOpen`).
	 */
	public function testSandbox(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$eUser = $this->createPerson();
		$this->enrollConfirmed($this->createDate($eCourse, 5), $eUser);

		$course = 'href="'.\learning\CourseUi::url($eCourse).'"';

		$this->setClock($this->day(5).' 09:00:00');

		$html = $this->renderHome($eUser);

		$this->assertTrue(str_contains($html, $course));
		$this->assertEquals(\structure\StructureSetting::hasPresentationPackage(), str_contains($html, 'href="/demarrer/amap"'), 'hors du bac à sable, un producteur sans AMAP a l\'encart qui en propose une, avec le site de présentation');

		$homeExtrasOpen = MainSetting::$homeExtrasOpen;
		MainSetting::$homeExtrasOpen = FALSE;

		try {

			$html = $this->renderHome($eUser);

			$this->assertFalse(str_contains($html, $course), 'rien sur le bac à sable');
			$this->assertFalse(str_contains($html, 'href="/demarrer/amap"'), 'l\'encart de l\'AMAP non plus');

		} finally {
			MainSetting::$homeExtrasOpen = $homeExtrasOpen;
		}

	}

	private function renderHome(\user\User $eUser): string {

		$this->actAs($eUser);

		// Ce que `main\PageLib::common()` pose avant toute page, et que l'accueil et son gabarit lisent
		$data = new \stdClass();
		$data->userDeletedAt = NULL;
		$data->ccStructureUser = \structure\StructureLib::getOnline();
		$data->nStructureUser = $data->ccStructureUser->countByDepth();
		$data->hasLearning = FALSE;
		$data->hasCommunityHome = FALSE;
		$data->notificationsUnseen = [];
		$data->tos = NULL;

		try {
			return $this->renderAction($this->replayPage('', NULL, 'GET', $eUser, [], data: $data, rethrow: TRUE));
		} finally {
			$this->actAs($this->eUserAdmin);
		}

	}

}
?>

<?php
namespace learning;

require_once __DIR__.'/LearningNetworkFixture.t.php';

/**
 * Une formation en ligne dont l'offre fait payer le stagiaire (`Course::TRAINEE`) ne prend aucune
 * inscription : seule une date a un circuit de paiement (`DateEnrollment::PAYING`), et une
 * inscription en ligne écrite sans lui serait confirmée sans rien payer. Le refus se juge sous le
 * verrou de `EnrollmentLib::create()`, donc aussi pour l'élément chargé avant que l'offre change.
 *
 * La même formation, sans offre payante, prend l'inscription : le test sait la trouver.
 *
 * Lancement : dev/test package=learning file=EnrollmentUnpaid
 */
class EnrollmentUnpaidTest extends LearningNetworkFixtureTest {

	public function testCreate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedOnline();

		$this->setOffer($eCourse, Course::TRAINEE);

		$this->actAs($this->eUserReader);
		$this->assertEquals([\FailAction::class, 'Enrollment::unpaid'], $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => ''] + self::PERSONAL), 'payante en ligne, l\'inscription refuse');
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(EnrollmentLib::getByUserAndCourse($this->eUserReader, $eCourse)->empty(), 'payante en ligne, aucune inscription écrite');

		$this->setOffer($eCourse, Course::NONE);

		$this->actAs($this->eUserReader);
		$this->assertEquals(\RedirectAction::class, $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => ''] + self::PERSONAL)[0], 'sans offre payante, l\'inscription s\'écrit');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals(Enrollment::CONFIRMED, EnrollmentLib::getByUserAndCourse($this->eUserReader, $eCourse)['status'], 'sans offre payante, la ligne est confirmée');

	}

	/**
	 * L'élément chargé quand l'offre était gratuite, écrit après qu'elle est devenue payante.
	 */
	public function testLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedOnline();

		$eEnrollment = new Enrollment([
			'user' => $this->eUserReader,
			'course' => $this->getCourse($eCourse['id']),
			'structure' => new \structure\Structure(),
		]);

		$this->assertTrue($eEnrollment->acceptCreate(), 'chargé gratuit, l\'élément s\'accepte');

		$this->setOffer($eCourse, Course::TRAINEE);

		$fw = new \FailWatch();
		EnrollmentLib::create($eEnrollment);
		$this->assertEquals([['Enrollment::unpaid', NULL]], $this->getFails($fw), 'devenue payante, create() refuse sous le verrou');

		$this->assertTrue(EnrollmentLib::getByUserAndCourse($this->eUserReader, $eCourse)->empty(), 'aucune inscription écrite');

	}

	private function seedOnline(): Course {

		$eCourse = $this->seed();

		$this->setOnlineConfirm(\structure\Community::IMMEDIATE);

		$this->createLesson($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 10);

		return $this->getCourse($eCourse['id']);

	}

	private function setOffer(Course $eCourse, string $offer): void {

		// Sans `build()`, qui fermerait l'offre payante tant que le paiement en ligne n'est pas ouvert
		// (`offer.paid`) ou que le réseau n'a pas de connexion pour encaisser (`offer.account`) : le
		// test veut l'état que le produit atteindra le jour où ils s'ouvrent.
		$eCourseOffer = $this->getCourse($eCourse['id']);
		$eCourseOffer['offer'] = $offer;
		CourseLib::update($eCourseOffer, ['offer']);

	}

}
?>

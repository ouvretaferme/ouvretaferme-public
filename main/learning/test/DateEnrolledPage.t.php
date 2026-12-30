<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * La page d'une date selon ce que sont ses inscrits : leur ordre, la date sans personne, complète ou
 * annulée. Chaque page se joue par sa route et se rend par sa vue ; l'écran se juge dans Chrome.
 *
 * Lancement : dev/test package=learning file=DateEnrolledPage
 */
class DateEnrolledPageTest extends LearningDateFixtureTest {

	/**
	 * Ce qui attend l'équipe vient d'abord : les demandes à confirmer passent devant les confirmées, quel
	 * que soit l'ordre des inscriptions, puis la liste d'attente, puis les annulées.
	 */
	public function testOrder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, 5);

		$eDateEnrollmentCanceled = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentConfirmed = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentRequested = $this->enrollRequested($eDate, $this->createPerson());

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentCanceled['id']), DateEnrollment::COMMUNITY);

		// Les deux places prises remplissent la date : la personne suivante attend.
		$eDate = $this->customizeDate($eDate, ['seats' => 2]);
		$eDateEnrollmentWaiting = $this->wait($eDate);

		$this->actAs($this->eUserAdmin);

		$html = $this->renderDate($eDate);

		$this->assertEquals([
			$eDateEnrollmentRequested['id'],
			$eDateEnrollmentConfirmed['id'],
			$eDateEnrollmentWaiting['id'],
			$eDateEnrollmentCanceled['id']
		], $this->getRows($html), 'à confirmer, confirmée, en attente, annulée');

		$this->assertTrue(str_contains($this->getRow($html, $eDateEnrollmentRequested), 'dateEnrollment:doConfirm'), 'la demande se confirme sur sa ligne');
		$this->assertFalse(str_contains($this->getRow($html, $eDateEnrollmentConfirmed), 'dateEnrollment:doConfirm'), 'pas la place déjà confirmée');
		$this->assertTrue(str_contains($this->getRow($html, $eDateEnrollmentWaiting), 'dateEnrollment:doGiveSeat'), 'une place se donne à qui attend');

	}

	/**
	 * Une date sans personne n'a ni ligne, ni export, ni suivi ; une date qui n'a que des annulées non plus,
	 * hors leur liste.
	 */
	public function testEmpty(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, 5);

		$this->actAs($this->eUserAdmin);

		$html = $this->renderDate($eDate);

		$this->assertEquals([], $this->getRows($html), 'aucune ligne');
		$this->assertFalse(str_contains($html, DateEnrollmentUi::urlExport($eDate)), 'rien à exporter');
		$this->assertTrue(str_contains($html, 'href="'.DateEnrollmentUi::urlCreateByCommunity($eDate).'"'), 'une personne s\'ajoute');

		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([$eDateEnrollment['id']], $this->getRows($this->renderDate($eDate)), 'la personne inscrite a sa ligne');

	}

	/**
	 * Une date annulée garde les personnes qui étaient inscrites, dans la liste des annulées et avec leur
	 * export, sans aucun geste d'inscription.
	 */
	public function testCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, 5);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->actAs($this->eUserAdmin);

		DateLib::cancel(DateLib::getById($eDate['id']));

		$html = $this->renderDate($eDate);

		$this->assertEquals([$eDateEnrollment['id']], $this->getRows($html), 'la personne reste lisible');
		$this->assertTrue(str_contains($html, 'href="'.DateEnrollmentUi::urlExport($eDate).'"'), 'et s\'exporte');
		$this->assertFalse(str_contains($html, DateEnrollmentUi::urlCreateByCommunity($eDate)), 'personne ne s\'ajoute');
		$this->assertFalse(str_contains($html, 'dateEnrollment:doConfirm'), 'rien ne se confirme');

	}

	/**
	 * La ligne d'une personne qui s'inscrit sur une date complète, par le chemin du panneau du membre.
	 */
	private function wait(Date $eDate): DateEnrollment {

		$eUser = $this->createPerson();

		$e = DateEnrollmentLib::getCreateElement($eDate, $eUser);
		$e['structure'] = new \structure\Structure();
		$e['trainee'] = DateEnrollment::FARMER;
		$e['committedAt'] = \Clock::datetime();

		DateEnrollmentLib::create($e);

		$e = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertEquals(DateEnrollment::WAITING, $e['status'], 'la date est complète, la personne attend');

		return $e;

	}

	/** @return int[] Les inscriptions des lignes de la page, dans leur ordre. */
	private function getRows(string $html): array {

		preg_match_all('~ id="learning-date-enrollment-([0-9]+)"~', $html, $matches);

		return array_map(intval(...), $matches[1]);

	}

	private function getRow(string $html, DateEnrollment $eDateEnrollment): string {
		return $this->getNode($html, 'learning-date-enrollment-'.$eDateEnrollment['id']);
	}

}
?>

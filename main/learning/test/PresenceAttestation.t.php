<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'attestation de présence d'une formation datée sans leçon (lot L8f) : à qui elle se délivre, son
 * envoi par l'équipe, une fois par place, et les trois endroits où elle se télécharge (la roue de la
 * liste des inscrits, la fiche de la formation, la page du jeton).
 *
 * Le PDF lui-même ne se rend pas ici : `PdfLib::build()` le fait lire par un navigateur sans tête,
 * qui ne voit pas la transaction du test. Les routes sont éprouvées sur leurs refus, le document sur
 * le HTML que la page signée rend.
 */
class PresenceAttestationTest extends LearningDateFixtureTest {

	const OBJECTIVES = 'Tenir le registre des traitements.';

	/**
	 * Une place confirmée et pointée d'une date finie, d'une formation sans leçon, et elle seule.
	 */
	public function testAccept(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->assertFalse($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'une date à venir');

		$eDate = $this->moveDate($eDate, -2);

		$this->assertFalse($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'une date finie, la place n\'est pas pointée');

		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$this->assertTrue($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'pointée sur une date finie');

		$eDateEnrollmentRequested = $this->enrollRequested($this->createDate($eCourse, 3), $this->createPerson());
		$this->moveDate($eDateEnrollmentRequested['date'], -2);
		$this->assertFalse($this->getPresenceLine($eDateEnrollmentRequested)->acceptPresenceAttestation(), 'une demande à confirmer');

		// Le même parcours sur une formation qui a une leçon : c'est l'attestation de suivi qui la couvre.
		[$eCourseLesson] = $this->seedCourse(quiz: FALSE, first: FALSE);

		$eDateLesson = $this->createDate($eCourseLesson, 2);
		$eDateEnrollmentLesson = $this->enrollConfirmed($eDateLesson, $this->createPerson());
		$this->moveDate($eDateLesson, -2);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentLesson['id']));

		$this->assertFalse($this->getPresenceLine($eDateEnrollmentLesson)->acceptPresenceAttestation(), 'une formation avec une leçon');

		$eDateCanceled = $this->createDate($eCourse, 4);
		$eDateEnrollmentCanceled = $this->enrollConfirmed($eDateCanceled, $this->createPerson());
		DateLib::cancel(DateLib::getById($eDateCanceled['id']));
		$this->moveDate($eDateCanceled, -2);

		$this->assertFalse($this->getPresenceLine($eDateEnrollmentCanceled)->acceptPresenceAttestation(), 'une date annulée');

	}

	/**
	 * L'envoi part à chaque place qui attend la sienne et la marque : un second geste n'envoie rien,
	 * une personne pointée ensuite part seule au suivant. Aucun e-mail n'est écrit en base, les
	 * adresses du décor étant hors de `MailSetting::$devSendOnly`.
	 */
	public function testSend(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollmentFirst = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentLater = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.presence-public@example.org');
		$eDateEnrollmentAbsent = $this->enrollConfirmed($eDate, $this->createPerson());

		$eDate = $this->moveDate($eDate, -2);

		$this->assertFalse($this->prepareAttestation($eDate)->acceptSendAttestations(), 'personne n\'est pointé');

		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentFirst['id']));
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentPublic['id']));

		$eDatePrepared = $this->prepareAttestation($eDate);
		$this->assertEquals([2, 0, NULL], [$eDatePrepared['attestationRecipients'], $eDatePrepared['attestationMailed'], $eDatePrepared['attestationMailedAt']], 'deux places attendent la leur');
		$this->assertTrue($eDatePrepared->acceptSendAttestations(), 'l\'envoi se propose');

		$lastMail = $this->getLastMail();

		$this->assertEquals(2, DateEnrollmentLib::sendAttestations(DateLib::getById($eDate['id'])), 'deux attestations parties');
		$this->assertEquals(0, DateEnrollmentLib::sendAttestations(DateLib::getById($eDate['id'])), 'un second geste n\'envoie rien');

		$this->assertTrue($this->getLine($eDateEnrollmentFirst['id'])['attestationMailedAt'] !== NULL, 'la place du compte est marquée');
		$this->assertTrue($this->getLine($eDateEnrollmentPublic['id'])['attestationMailedAt'] !== NULL, 'la place sans compte aussi');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollmentAbsent['id'])['attestationMailedAt'], 'pas l\'absente');

		$eDatePrepared = $this->prepareAttestation($eDate);
		$this->assertEquals([0, 2], [$eDatePrepared['attestationRecipients'], $eDatePrepared['attestationMailed']], 'plus rien à envoyer');
		$this->assertFalse($eDatePrepared->acceptSendAttestations(), 'l\'envoi ne se propose plus');

		$this->assertEquals([\FailAction::class, 'learning\Date::attestationsAlreadyMailed'], $this->executePage('learning/date:doSendAttestations', ['id' => (string)$eDate['id']]), 'refusé, rien à envoyer');

		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentLater['id']));

		$this->assertEquals(1, $this->prepareAttestation($eDate)['attestationRecipients'], 'la personne pointée ensuite attend la sienne');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/date:doSendAttestations', ['id' => (string)$eDate['id']]), 'le geste de l\'équipe l\'envoie');
		$this->assertTrue($this->getLine($eDateEnrollmentLater['id'])['attestationMailedAt'] !== NULL, 'et la marque');

		$this->assertEquals($lastMail, $this->getLastMail(), 'aucun e-mail écrit en base');

		$mails = DateEnrollmentLib::getMails($this->getPresenceLine($eDateEnrollmentPublic), 'attestationMailed');
		$this->assertEquals(1, count($mails), 'un e-mail par place');
		$this->assertTrue(str_contains(implode(' ', $mails[0]['content']), '/inscription/'.$eDateEnrollmentPublic['token']), 'la place sans compte est menée à sa page du jeton');

	}

	/**
	 * L'envoi n'est proposé qu'au réseau, sur une date finie d'une formation sans leçon.
	 */
	public function testSendRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->assertEquals([\NotExpectedAction::class, NULL], $this->executePage('learning/date:doSendAttestations', ['id' => (string)$eDate['id']]), 'refusé sur une date à venir');

		$this->moveDate($eDate, -2);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$this->actAs($this->eUserReader);

		$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage('learning/date:doSendAttestations', ['id' => (string)$eDate['id']]), 'refusé hors du réseau');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['attestationMailedAt'], 'rien n\'est marqué');

	}

	/**
	 * La route du compte refuse une autre personne et une place sans présence ; celle du jeton refuse
	 * une place sans présence. La fiche propose le téléchargement à la seule place pointée.
	 */
	public function testRoutes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eUser = $this->createPerson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.presence-jeton@example.org');
		$this->moveDate($eDate, -2);

		$path = 'formation/date/inscription/'.$eDateEnrollment['id'].'/attestation';
		$pathToken = 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/inscription/'.$eDateEnrollmentPublic['token'].'/attestation';

		$this->actAs($eUser);

		$this->assertEquals(\FailAction::class, $this->executeView($path, []), 'la place n\'est pas pointée');
		$this->assertEquals(\FailAction::class, $this->executeView($pathToken, []), 'ni celle du jeton');
		$this->assertFalse(str_contains($this->getFicheHtml($eCourse), DateEnrollmentUi::urlPresence($eDateEnrollment)), 'la fiche ne propose rien');

		$this->actAs($this->eUserAdmin);

		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$this->actAs($this->eUserReader);

		$this->assertEquals(\NotAllowedAction::class, $this->executeView($path, []), 'une autre personne');

		$this->actAs($eUser);

		$fiche = $this->getFicheHtml($eCourse);
		$this->assertTrue(str_contains($fiche, DateEnrollmentUi::urlPresence($eDateEnrollment)), 'la fiche propose la sienne, vers la route du compte');

		// Une seconde date pointée : une attestation par date.
		$this->actAs($this->eUserAdmin);

		$eDateSecond = $this->createDate($eCourse, 3);
		$eDateEnrollmentSecond = $this->enrollConfirmed($eDateSecond, $eUser);
		$this->moveDate($eDateSecond, -1);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentSecond['id']));

		$this->actAs($eUser);

		$fiche = $this->getFicheHtml($eCourse);
		$this->assertTrue(str_contains($fiche, DateEnrollmentUi::urlPresence($eDateEnrollment)) and str_contains($fiche, DateEnrollmentUi::urlPresence($eDateEnrollmentSecond)), 'deux attestations sur la fiche');

		// La page du jeton : la porte paraît une fois la place pointée.
		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);
		$ui = new DatePublicUi($eStructureCommunity, \structure\CommunityLib::getByStructure($eStructureCommunity), FALSE);

		$this->assertFalse(str_contains($ui->getEnrollment($this->getPresenceLine($eDateEnrollmentPublic)), '/attestation'), 'la page du jeton ne propose rien');

		$this->actAs($this->eUserAdmin);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentPublic['id']));

		$this->assertTrue(str_contains($ui->getEnrollment($this->getPresenceLine($eDateEnrollmentPublic)), '/inscription/'.$eDateEnrollmentPublic['token'].'/attestation'), 'puis la sienne');

	}

	/**
	 * La page d'une date finie : l'envoi des attestations quand une personne est pointée, et l'attestation
	 * de la seule place pointée.
	 */
	public function testList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentAbsent = $this->enrollConfirmed($eDate, $this->createPerson());

		$eDate = $this->moveDate($eDate, -2);

		$this->actAs($this->eUserAdmin);

		$this->assertFalse(str_contains($this->renderDate($eDate), 'date:sendAttestations'), 'personne n\'est pointé, rien à envoyer');

		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$html = $this->renderDate($eDate);
		$this->assertTrue(str_contains($html, 'href="/learning/date:sendAttestations?id='.$eDate['id'].'"'), 'une personne pointée, l\'envoi parait');
		$this->assertTrue(str_contains($html, 'href="'.DateEnrollmentUi::urlPresence($eDateEnrollment).'"'), 'sa ligne mène à son attestation');
		$this->assertFalse(str_contains($html, DateEnrollmentUi::urlPresence($eDateEnrollmentAbsent)), 'pas celle de l\'absente');

		DateEnrollmentLib::sendAttestations(DateLib::getById($eDate['id']));

		$this->assertEquals(\Clock::date(), substr($this->prepareAttestation($eDate)['attestationMailedAt'], 0, 10), 'l\'état après l\'envoi, au jour de l\'envoi');
		$this->assertFalse(str_contains($this->renderDate($eDate), 'date:sendAttestations'), 'tout est parti, le geste aussi');

	}

	/**
	 * Le pointage par l'interrupteur de la liste (lot G196) : l'action écrit la présence, et ce que sa
	 * réponse redessine, la ligne et le suivi de la date, se rend comme après un rechargement complet de la
	 * page. La première personne pointée fait paraitre les envois, la dernière dépointée les retire.
	 */
	public function testAttendResponse(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$this->enrollConfirmed($eDate, $this->createPerson());

		$eDate = $this->moveDate($eDate, -2);

		$this->actAs($this->eUserAdmin);

		$id = 'learning-date-enrollment-'.$eDateEnrollment['id'];

		$this->assertFalse(str_contains($this->getNode($this->renderDate($eDate), 'learning-date-follow'), 'date:sendAttestations'), 'personne n\'est pointé, rien à envoyer');

		$response = $this->executeView('learning/dateEnrollment:doAttend', ['id' => (string)$eDateEnrollment['id']], 'POST');
		$this->assertTrue($response instanceof \stdClass, 'le pointage répond');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['attendedAt'] !== NULL, 'la présence est écrite');
		$this->assertEquals(1, $response->eDate['attended'], 'une personne pointée');

		$drawn = $this->getDrawn($response);

		$this->assertEquals(['learning-date-attend', $id, 'learning-date-follow'], array_keys($drawn), 'la réponse redessine le compte de l\'appel, la ligne et le suivi, rien d\'autre');
		$this->assertTrue(str_contains($drawn['learning-date-follow'], 'date:sendAttestations'), 'la première personne pointée fait paraitre l\'envoi');
		$this->assertDrawn($eDate, $drawn, 'pointée');

		$response = $this->executeView('learning/dateEnrollment:doUnattend', ['id' => (string)$eDateEnrollment['id']], 'POST');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['attendedAt'], 'la présence est retirée');

		$drawn = $this->getDrawn($response);

		$this->assertFalse(str_contains($drawn['learning-date-follow'], 'date:sendAttestations'), 'la dernière dépointée le retire');
		$this->assertDrawn($eDate, $drawn, 'dépointée');

	}

	/**
	 * Une formation sans objectifs ne délivre pas d'attestation, que la loi veut citant ses objectifs :
	 * le suivi de la date mène à l'éditeur, où ils s'écrivent, à la place de l'envoi ; la personne
	 * n'a rien à télécharger, sans message ; le serveur refuse l'envoi en le disant, et le
	 * téléchargement. Une fois les objectifs écrits, tout se délivre.
	 */
	public function testWithoutObjectives(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson(objectives: FALSE);

		$eUser = $this->createPerson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.presence-objectifs@example.org');
		$eDate = $this->moveDate($eDate, -2);

		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentPublic['id']));

		$eDateEnrollmentPresence = $this->getPresenceLine($eDateEnrollment);
		$this->assertTrue($eDateEnrollmentPresence->hasPresenceAttestation(), 'la place relève de l\'attestation');
		$this->assertFalse($eDateEnrollmentPresence->acceptPresenceAttestation(), 'qui ne se délivre pas sans objectifs');

		$eDatePrepared = $this->prepareAttestation($eDate);
		$this->assertEquals(2, $eDatePrepared['attestationRecipients'], 'deux places l\'attendent');
		$this->assertFalse($eDatePrepared->acceptSendAttestations(), 'l\'envoi ne s\'ouvre pas');

		$this->actAs($this->eUserAdmin);

		$html = $this->renderDate($eDate);
		$this->assertFalse(str_contains($html, 'date:sendAttestations'), 'pas d\'envoi');
		$this->assertTrue(str_contains($this->getNode($html, 'learning-date-follow'), 'href="'.CourseUi::urlEdition($eCourse).'"'), 'le suivi mène aux objectifs');
		$this->assertFalse(str_contains($html, DateEnrollmentUi::urlPresence($eDateEnrollment)), 'sans attestation à télécharger');

		$lastMail = $this->getLastMail();

		$this->assertEquals([\FailAction::class, 'learning\Date::attestationsObjectives'], $this->executePage('learning/date:doSendAttestations', ['id' => (string)$eDate['id']]), 'l\'envoi refusé, en le disant');
		$this->assertEquals([NULL, NULL], [$this->getLine($eDateEnrollment['id'])['attestationMailedAt'], $this->getLine($eDateEnrollmentPublic['id'])['attestationMailedAt']], 'rien n\'est marqué');
		$this->assertEquals($lastMail, $this->getLastMail(), 'aucun e-mail écrit en base');

		$path = 'formation/date/inscription/'.$eDateEnrollment['id'].'/attestation';
		$pathToken = 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/inscription/'.$eDateEnrollmentPublic['token'].'/attestation';

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);
		$ui = new DatePublicUi($eStructureCommunity, \structure\CommunityLib::getByStructure($eStructureCommunity), FALSE);

		$this->assertEquals(\FailAction::class, $this->executeView($pathToken, []), 'le téléchargement du jeton refusé');
		$this->assertFalse(str_contains($ui->getEnrollment($this->getPresenceLine($eDateEnrollmentPublic)), '/attestation'), 'la page du jeton ne propose rien');

		$this->actAs($eUser);

		$this->assertEquals(\FailAction::class, $this->executeView($path, []), 'le téléchargement du compte refusé');
		$fiche = $this->getFicheHtml($eCourse);
		$this->assertFalse(str_contains($fiche, DateEnrollmentUi::urlPresence($eDateEnrollment)), 'la fiche ne propose rien');
		$this->assertFalse(str_contains($fiche, 'course:updateDetails'), 'et ne mène pas aux objectifs');

		$this->actAs($this->eUserAdmin);

		$this->writeObjectives($eCourse);

		$this->assertTrue($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'les objectifs écrits, elle se délivre');

		$html = $this->renderDate($eDate);
		$this->assertTrue(str_contains($html, 'date:sendAttestations?id='.$eDate['id']), 'l\'envoi revient');
		$this->assertTrue(str_contains($html, DateEnrollmentUi::urlPresence($eDateEnrollment)), 'la roue propose l\'attestation');

	}

	/**
	 * Le document de la page signée : la présence entière, puis partielle quand l'équipe corrige les
	 * heures, et le lieu de la séance en présentiel.
	 */
	public function testDocument(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson();

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$this->moveDate($eDate, -2);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);

		$html = strip_tags(new AttestationUi()->getPresence($this->getPresenceLine($eDateEnrollment), $eStructureCommunity, \Clock::date()));

		$this->assertTrue(str_contains($html, 'Attestation de présence'), 'le titre');
		$this->assertTrue(str_contains($html, 'De présence'), 'la durée de présence');
		$this->assertFalse(str_contains($html, 'De présence, sur'), 'entière');
		$this->assertTrue(str_contains($html, 'Salle des fêtes, Crest'), 'le lieu');
		$this->assertTrue(str_contains($html, 'Cette attestation ne vaut pas certification.'), 'la mention');

		// Les quatre mentions de l'article L6353-1 du code du travail.
		$this->assertTrue(str_contains($html, 'Objectifs de la formation') and str_contains($html, 'Tenir le registre des traitements.'), 'les objectifs, avec leur texte');
		$this->assertTrue(str_contains($html, 'Nature de l\'action'), 'la nature de l\'action');
		$this->assertTrue(str_contains($html, 'De présence'), 'la durée');
		$this->assertTrue(str_contains($html, 'Évaluation des acquis'), 'l\'évaluation des acquis');

		$eDateEnrollmentPartial = $this->getLine($eDateEnrollment['id']);
		$eDateEnrollmentPartial['attendedMinutes'] = 60;
		DateEnrollmentLib::update($eDateEnrollmentPartial, ['attendedMinutes']);

		$html = strip_tags(new AttestationUi()->getPresence($this->getPresenceLine($eDateEnrollment), $eStructureCommunity, \Clock::date()));

		$this->assertTrue(str_contains($html, 'De présence, sur'), 'partielle');
		$this->assertTrue(str_contains($html, 'Elle porte sur'), 'la note le dit');

	}

	/**
	 * Les objectifs listés (G195, lot 1). Une formation qui n'a jamais posé sa liste rend les objectifs de
	 * son texte comme avant la liste : la section de l'attestation est exactement la valeur de l'éditeur,
	 * `\editor\EditorUi::value()` sur le texte, que l'attestation rendait avant, à l'identifiant tiré
	 * au hasard près. Une fois la liste posée, l'attestation la lit en puces et tait le texte, qui reste en
	 * base. Vidée ensuite, la liste ne rend pas le texte : l'attestation ne se délivre plus.
	 */
	public function testObjectivesListed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseWithoutLesson(objectives: FALSE);

		// Le texte tel que l'éditeur l'écrivait avant la liste, posé par le Lib : le panneau n'écrit plus que
		// la liste, et `build()` n'a rien à vérifier sur une valeur que l'éditeur produisait.
		$text = '<main><p>À la fin de la journée :</p><ul><li><p>Tenir le registre des traitements.</p></li><li><p>Classer les factures &amp; les bons.</p></li></ul></main>';

		$eCourseText = $this->getCourse($eCourse['id']);
		$eCourseText['objectives'] = $text;
		CourseLib::update($eCourseText, ['objectives']);

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$this->moveDate($eDate, -2);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);

		$normalize = fn(string $html): string => preg_replace('/reador-[0-9a-f]+/', 'reador-x', $html);

		$this->assertTrue($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'le texte suffit à délivrer l\'attestation');

		$html = $normalize(new AttestationUi()->getPresence($this->getPresenceLine($eDateEnrollment), $eStructureCommunity, \Clock::date()));
		$before = $normalize(new \editor\EditorUi()->value($text));

		$this->assertEquals(1, substr_count($html, $before), 'sans liste, la section des objectifs est la valeur de l\'éditeur que l\'attestation rendait avant la liste');

		$this->assertEquals(\ReloadAction::class, $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1', 'id' => ['', ''], 'label' => ['Tenir le registre des traitements.', 'Classer les factures & les bons.']],
		])[0], 'la liste se pose');

		$html = $normalize(new AttestationUi()->getPresence($this->getPresenceLine($eDateEnrollment), $eStructureCommunity, \Clock::date()));
		$after = $normalize(new \editor\EditorUi()->value('<main><ul><li><p>Tenir le registre des traitements.</p></li><li><p>Classer les factures &amp; les bons.</p></li></ul></main>'));

		$this->assertEquals(1, substr_count($html, $after), 'la liste posée, l\'attestation la lit en puces, sous la même forme');
		$this->assertFalse(str_contains($html, 'la fin de la journ'), 'et tait le texte');
		$this->assertEquals($text, $this->getCourse($eCourse['id'])['objectives'], 'qui reste en base, intact');

		$this->assertEquals(\ReloadAction::class, $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1'],
		])[0], 'la liste se vide');

		$this->assertFalse($this->getPresenceLine($eDateEnrollment)->acceptPresenceAttestation(), 'vidée, elle ne rend pas le texte : l\'attestation ne se délivre plus');

	}

	/**
	 * La formation du décor sans chapitre ni leçon, publiée, sur place, ouverte aux fermes du réseau.
	 * Ses objectifs s'écrivent par le panneau du détail, comme l'équipe le fait, sauf quand le test
	 * éprouve leur absence.
	 */
	private function seedCourseWithoutLesson(bool $objectives = TRUE): Course {

		$eCourse = $this->seed(Course::ONSITE);

		$this->assertEquals([], $this->shareNetwork($eCourse), 'formation ouverte aux membres du réseau');

		if($objectives) {
			$this->writeObjectives($eCourse);
		}

		return $this->getCourse($eCourse['id']);

	}

	private function writeObjectives(Course $eCourse): void {

		$this->assertEquals(\ReloadAction::class, $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1', 'id' => [''], 'label' => [self::OBJECTIVES]],
		])[0], 'les objectifs s\'écrivent');

	}

	/**
	 * La place telle que la route et la page signée la jugent : `lessons` posé.
	 */
	private function getPresenceLine(DateEnrollment $eDateEnrollment): DateEnrollment {

		$e = $this->getLine($eDateEnrollment['id']);

		DateEnrollmentLib::fillLessons(new \Collection([$e]));
		DateEnrollmentLib::fillLevels($e);
		DateSignatureLib::fillTodo($e);
		DateEnrollmentLib::fillAttendedByDate(new \Collection([$e['date']]));
		$e['eReview'] = ReviewLib::getForDateEnrollment($e);

		return $e;

	}

	/**
	 * La date telle que la liste et le panneau de l'envoi la préparent.
	 */
	private function prepareAttestation(Date $eDate): Date {

		$eDate = $this->prepareDate($eDate);

		DateEnrollmentLib::fillAttestationRecipients($eDate, DateEnrollmentLib::getByDate($eDate));

		return $eDate;

	}

	private function getFicheHtml(Course $eCourse): string {

		$data = $this->executeView('formation/'.$eCourse['id'], []);
		$this->assertTrue($data instanceof \stdClass, 'la fiche s\'ouvre : '.(is_string($data) ? $data : ''));

		if(is_string($data)) {
			return '';
		}

		return new CourseUi()->getFiche($data->eCourse, $data->cChapter, $data->cStaff, $data->eEnrollment, $data->cProgress, $data->cStructure, $data->isLogged, $data->cDate);

	}

}
?>

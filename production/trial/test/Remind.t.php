<?php
namespace trial;

/**
 * Les relances : l'objet et le message que l'équipe écrit, qui passent par `build()` sans s'écrire,
 * une relance par jour et par participant, de l'équipe ou de la tâche, et jamais sur un essai qui n'est
 * plus en cours ni à un participant qui a terminé.
 *
 * Lancement : dev/test package=trial file=Remind
 */
class RemindTest extends SaisieDecorTest {

	private Trial $eTrial;

	public function setUp(): void {

		parent::setUp();

		$this->eTrial = $this->createOpenTrial();

	}

	private function build(Trial $eTrial, array $input): \FailWatch {

		$fw = new \FailWatch();

		$eTrial->build(TrialLib::getPropertiesRemind(), $input);

		return $fw;

	}

	private function getRemindedAt(\user\User $eUser): ?string {
		return ParticipantLib::getById($this->getParticipant($this->eTrial, $eUser)['id'])['remindedAt'];
	}

	public function testBuild(): void {

		$eTrial = TrialLib::getById($this->eTrial['id']);

		$this->assertTrue($this->build($eTrial, ['reminderSubject' => '', 'reminderMessage' => 'Bonjour'])->has('Trial::reminderSubject.required'), 'un objet vide est refusé');
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => 'Objet', 'reminderMessage' => '  '])->has('Trial::reminderMessage.required'), 'un message fait d\'espaces est refusé');
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => str_repeat('a', TrialSetting::REMINDER_SUBJECT_MAX + 1), 'reminderMessage' => 'Bonjour'])->has('Trial::reminderSubject.check'), 'un objet trop long est refusé');
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => 'Objet', 'reminderMessage' => str_repeat('a', TrialSetting::REMINDER_MESSAGE_MAX + 1)])->has('Trial::reminderMessage.check'), 'un message trop long est refusé');
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => ['a'], 'reminderMessage' => 'Bonjour'])->has('Trial::reminderSubject.check'), 'un objet posté en tableau est refusé, sans erreur');
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => 'Objet', 'reminderMessage' => ['a']])->has('Trial::reminderMessage.check'), 'un message posté en tableau est refusé, sans erreur');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => "Un\nobjet   sur\r\ndeux lignes", 'reminderMessage' => "Ligne 1\nLigne 2"])->ok());
		$this->assertEquals('Un objet sur deux lignes', $eTrial['reminderSubject'], 'l\'objet est ramené à une ligne');
		$this->assertEquals("Ligne 1\nLigne 2", $eTrial['reminderMessage'], 'le message garde ses lignes');

	}

	public function testRemindOncePerDay(): void {

		$this->setClock('2026-06-10 09:00:00');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->build($eTrial, ['reminderSubject' => 'Objet', 'reminderMessage' => 'Message'])->ok());

		$cParticipant = ParticipantLib::getToRemind($eTrial);
		$this->assertEquals(2, $cParticipant->count(), 'les deux participants n\'ont pas terminé');

		$this->assertEquals(2, TrialLib::remind($eTrial, $cParticipant), 'la relance part aux deux');
		$this->assertEquals(0, TrialLib::remind($eTrial, ParticipantLib::getToRemind($eTrial)), 'pas de seconde relance le même jour');
		$this->assertTrue(ParticipantLib::isRemindedToday(ParticipantLib::getToRemind($eTrial)->first()), 'le panneau la voit');

		$eTrialRead = TrialLib::getById($this->eTrial['id']);
		$this->assertEquals($eTrial['name'], $eTrialRead['name'], 'rien ne s\'écrit sur l\'essai');
		$this->assertFalse($eTrialRead->offsetExists('reminderSubject'), 'l\'objet ne se relit pas');

		$this->setClock('2026-06-11 09:00:00');
		$this->assertEquals(2, TrialLib::remind($eTrial, ParticipantLib::getToRemind($eTrial)), 'le lendemain, la relance repart');

	}

	public function testRemindTargets(): void {

		$this->setClock('2026-06-10 09:00:00');

		$eParticipant = $this->getParticipant($this->eTrial, $this->eUserMember);
		ParticipantLib::start($eParticipant);
		$eParticipant = $this->getParticipant($this->eTrial, $this->eUserMember);
		$eParticipantRead = ParticipantLib::getToRemind($this->eTrial)[$eParticipant['id']];

		ParticipantLib::finish($eParticipant);

		$this->assertFalse(ParticipantLib::getToRemind($this->eTrial)->offsetExists($eParticipant['id']), 'un participant qui a terminé n\'est plus à relancer');
		$this->assertFalse(ParticipantLib::remind($eParticipantRead), 'lu avant qu\'il termine, il ne reçoit rien');
		$this->assertEquals(NULL, $this->getRemindedAt($this->eUserMember));

		$eParticipantStaff = ParticipantLib::getToRemind($this->eTrial)->first();

		$fw = new \FailWatch();
		TrialLib::close(TrialLib::getById($this->eTrial['id']));
		$this->assertTrue($fw->ok());

		$this->assertFalse(TrialLib::getById($this->eTrial['id'])->acceptRemind(), 'un essai clôturé ne se relance pas');
		$this->assertFalse(ParticipantLib::remind($eParticipantStaff), 'un essai clôturé pendant la tâche n\'envoie plus');
		$this->assertEquals(NULL, $this->getRemindedAt($this->eUserStaff));

	}

	public function testRemindAll(): void {

		$this->setClock('2026-06-01 10:00:00');
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['deadline' => '2026-06-20', 'reminder' => 1, 'reminderDays' => 7])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays', 'deadline']);

		$this->setClock('2026-06-12 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->empty(), 'huit jours avant, rien ne part');

		$this->setClock('2026-06-13 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->notEmpty(), 'sept jours avant, l\'essai se relance');

		TrialLib::remindAll();
		$this->assertTrue($this->getRemindedAt($this->eUserMember) !== NULL, 'la tâche relance');

		TrialLib::remindAll();
		$this->assertEquals('2026-06-13 07:45:00', $this->getRemindedAt($this->eUserMember), 'rejouée le même jour, elle n\'envoie rien de plus');

		$this->setClock('2026-06-19 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->empty(), 'la veille, plus rien ne part');

		$this->setClock('2026-06-20 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->empty(), 'le jour même, rien ne part');

		// La veille devient le jour de la relance, pour que seule la fonction éteinte l'arrête.
		$this->setClock('2026-06-18 07:45:00');
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'reminderDays' => 1, 'deadline' => '2026-06-20'])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays']);

		$this->setClock('2026-06-19 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->notEmpty(), 'à un jour, la veille se relance');
		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		TrialLib::remindAll();
		$this->assertEquals('2026-06-13 07:45:00', $this->getRemindedAt($this->eUserMember), 'un groupe dont la fonction est éteinte n\'envoie rien');

	}

	/**
	 * Les propriétés de relance dans l'ordre où la modification les construit : `reminder`, puis
	 * `deadline`, puis `reminderDays`, chacun lisant les précédents.
	 */
	private function buildSettings(Trial $eTrial, array $input): \FailWatch {

		$fw = new \FailWatch();

		$properties = array_values(array_intersect(TrialLib::getPropertiesUpdate()($eTrial), ['reminder', 'reminderDays', 'deadline']));
		$eTrial->build($properties, $input);

		return $fw;

	}

	public function testReminderDaysBuild(): void {

		$this->setClock('2026-06-01 10:00:00');

		$input = ['reminder' => 1, 'deadline' => '2026-06-20'];

		foreach(['0', '366', '-3', '2,5', '2.5'] as $days) {
			$fw = $this->buildSettings(TrialLib::getById($this->eTrial['id']), $input + ['reminderDays' => $days]);
			$this->assertTrue($fw->has('Trial::reminderDays.check'), 'le nombre de jours « '.$days.' » est refusé');
		}

		$fw = $this->buildSettings(TrialLib::getById($this->eTrial['id']), $input + ['reminderDays' => '']);
		$this->assertTrue($fw->has('Trial::reminderDays.required'), 'avec relance, un nombre de jours vide est requis');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'deadline' => '2027-06-20', 'reminderDays' => '365'])->ok(), 'la borne haute est acceptée');
		$this->assertEquals(365, $eTrial['reminderDays']);

		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '10', 'deadline' => ''])->has('Trial::deadline.required'), 'en modification, une relance sans date limite est refusée');

	}

	public function testReminderDaysIgnored(): void {

		$this->setClock('2026-06-01 10:00:00');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'reminderDays' => '12', 'deadline' => '2026-06-20'])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays', 'deadline']);

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 0, 'reminderDays' => '', 'deadline' => ''])->ok(), 'sans relance, le champ vidé ne se juge pas');
		$this->assertEquals(12, $eTrial['reminderDays'], 'sans relance, le nombre de jours ne change pas');
		TrialLib::update($eTrial, ['reminder', 'deadline']);

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertFalse($eTrial['reminder']);
		$this->assertEquals(12, $eTrial['reminderDays'], 'le nombre de jours se garde quand la relance s\'éteint');

	}

	public function testReminderDaysDates(): void {

		$this->setClock('2026-06-01 10:00:00');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'reminderDays' => '10', 'deadline' => '2026-06-20'])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays', 'deadline']);

		$expected = [
			'2026-06-09' => FALSE,
			'2026-06-10' => TRUE,
			'2026-06-11' => FALSE,
			'2026-06-19' => FALSE,
			'2026-06-20' => FALSE,
		];

		foreach($expected as $date => $remind) {
			$this->setClock($date.' 07:45:00');
			$this->assertEquals($remind, TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->notEmpty(), 'à 10 jours, le '.$date);
		}

		$this->setClock('2026-06-01 10:00:00');
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'reminderDays' => '1', 'deadline' => '2026-06-20'])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays', 'deadline']);

		$this->setClock('2026-06-19 07:45:00');
		$this->assertEquals(1, TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->count(), 'à 1 jour, la relance part la veille');

		$this->setClock('2026-06-18 07:45:00');
		$this->assertTrue(TrialLib::getToRemind()->find(fn(Trial $e) => $e->is($this->eTrial))->empty(), 'à 1 jour, rien l\'avant-veille');

	}

	public function testReminderDaysPassed(): void {

		$this->setClock('2026-06-01 10:00:00');

		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '19', 'deadline' => '2026-06-20'])->has('Trial::reminderDays.passed'), 'une relance qui tomberait aujourd\'hui est refusée');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '25', 'deadline' => '2026-06-20'])->has('Trial::reminderDays.passed'), 'une relance qui tomberait avant aujourd\'hui est refusée');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '1', 'deadline' => '2026-05-20'])->has('Trial::reminderDays.passed'), 'une date limite passée est refusée');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '18', 'deadline' => '2026-06-20'])->ok(), 'une relance qui tombe demain est acceptée');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 0, 'reminderDays' => '30', 'deadline' => '2026-06-20'])->ok(), 'sans relance, rien ne se juge');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($this->buildSettings($eTrial, ['reminder' => 1, 'reminderDays' => '10', 'deadline' => '2026-06-20'])->ok());
		TrialLib::update($eTrial, ['reminder', 'reminderDays', 'deadline']);

		// La relance du 10 est partie : l'essai se modifie encore sans que ses réglages soient rejugés.
		$this->setClock('2026-06-15 10:00:00');

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$fw = new \FailWatch();
		$eTrial->build(TrialLib::getPropertiesUpdate()($eTrial), [
			'season' => $eTrial['season'],
			'name' => 'Un autre titre',
			'description' => '',
			'reminder' => 1,
			'reminderDays' => '10',
			'deadline' => '2026-06-20',
			'anonymous' => 0,
		]);
		$this->assertTrue($fw->ok(), 'une relance déjà partie ne bloque pas un changement de titre');

		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '6', 'deadline' => '2026-06-20'])->has('Trial::reminderDays.passed'), 'un nombre de jours changé se juge');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '10', 'deadline' => '2026-06-24'])->has('Trial::reminderDays.passed'), 'une date limite changée se juge');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '3', 'deadline' => '2026-06-20'])->ok(), 'un nombre de jours qui tombe plus tard est accepté');
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 0, 'reminderDays' => '10', 'deadline' => '2026-06-20'])->ok(), 'la relance s\'éteint toujours');

		// Le passage d'une relance éteinte à une relance allumée se juge, même à réglages égaux.
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->buildSettings($eTrial, ['reminder' => 0, 'reminderDays' => '10', 'deadline' => '2026-06-20']);
		TrialLib::update($eTrial, ['reminder']);
		$this->assertTrue($this->buildSettings(TrialLib::getById($this->eTrial['id']), ['reminder' => 1, 'reminderDays' => '10', 'deadline' => '2026-06-20'])->has('Trial::reminderDays.passed'), 'rallumer une relance passée est refusé');

	}

	public function testRights(): void {

		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertTrue($eTrial->assertRemind(), 'l\'équipe relance un essai en cours');

		$this->setUser($this->eUserMember);
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertFalse($eTrial->assertRemind(), 'un membre hors de l\'équipe ne relance pas');

		$this->setUser($this->eUserOther);
		$eTrial = TrialLib::getById($this->eTrial['id']);
		$this->assertFalse($eTrial->canWrite(), 'l\'équipe d\'un autre groupe ne relance pas');

		$this->setUser($this->eUserStaff);
		$eTrialDraft = $this->createTrial();
		$this->assertFalse($eTrialDraft->acceptRemind(), 'un essai en préparation ne se relance pas');

	}

}
?>

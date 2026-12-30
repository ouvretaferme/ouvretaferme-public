<?php
namespace trial;

/**
 * Les participants d'un essai : l'invitation par l'équipe, les numéros, le démarrage, l'envoi des
 * invitations, la saisie commencée et terminée, le départ qui efface tout.
 *
 * Lancement : dev/test package=trial file=Participant
 */
class ParticipantTest extends SaisieDecorTest {

	public function testInvite(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($eTrial->assertInvite(), 'l\'équipe invite pendant la préparation');

		$this->setUser($this->eUserMember);
		$this->assertFalse($eTrial->assertInvite(), 'un membre hors de l\'équipe n\'invite pas');

		$this->setUser($this->eUserStaff);

		$this->assertTrue($this->invite($eTrial, [])->ko(), 'aucune personne cochée');
		$this->assertTrue($this->invite($eTrial, [$this->eUserOther])->ko(), 'une personne hors du groupe est refusée, même postée à la main');
		$this->assertEquals(0, ParticipantLib::getByTrial($eTrial)->count(), 'le refus n\'écrit rien');

		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok(), 'un membre du groupe est invité');
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ko(), 'le même membre ne participe pas deux fois');

		$this->assertTrue($this->invite($eTrial, [$this->eUserStaff, $this->eUserMember])->has('Participant::user.duplicate'), 'une invitation qui nomme un participant se refuse en entier');
		$this->assertTrue($this->getParticipant($eTrial, $this->eUserStaff)->empty(), 'le refus n\'a invité personne');
		$this->assertEquals(1, TrialLib::getById($eTrial['id'])['participantNumber'], 'ni consommé de numéro');
		$this->assertTrue($this->invite($eTrial, [$this->eUserStaff])->ok(), 'l\'essai accueille encore un participant');
		$this->assertEquals(2, $this->getParticipant($eTrial, $this->eUserStaff)['number'], 'sous le numéro suivant');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertTrue($eParticipant->notEmpty(), 'le participant existe');
		$this->assertEquals(NULL, $eParticipant['invitedAt'], 'en préparation, l\'invitation ne part pas');
		$this->assertEquals(0, ParticipantLib::getToInvite()->find(fn(Participant $e) => $e['trial']->is($eTrial))->count(), 'la tâche d\'envoi ne voit pas un essai en préparation');

	}

	public function testNumbers(): void {

		$eTrial = $this->createTrial();

		$this->invite($eTrial, [$this->eUserMember, $this->eUserStaff]);

		$eParticipantMember = $this->getParticipant($eTrial, $this->eUserMember);
		$eParticipantStaff = $this->getParticipant($eTrial, $this->eUserStaff);
		$this->assertEquals([1, 2], [$eParticipantMember['number'], $eParticipantStaff['number']], 'numéros dans l\'ordre de l\'invitation');

		ParticipantLib::delete($eParticipantStaff);

		$this->invite($eTrial, [$this->eUserStaff]);
		$this->assertEquals(3, $this->getParticipant($eTrial, $this->eUserStaff)['number'], 'un numéro libéré ne se réattribue pas');

	}

	public function testStart(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');

		$fw = new \FailWatch();
		TrialLib::start(TrialLib::getById($eTrial['id']));
		$this->assertTrue($fw->has('Trial::start.participants'), 'pas de démarrage sans participant');
		$this->assertTrue(TrialLib::getById($eTrial['id'])->isDraft(), 'l\'essai reste en préparation');

		$eTrial = $this->createOpenTrial();
		$this->assertTrue($eTrial->isOpen(), 'l\'essai est lancé');
		$this->assertFalse($eTrial->acceptDelete(), 'un essai lancé ne se supprime plus');

	}

	public function testInviteOnce(): void {

		$eTrial = $this->createOpenTrial();

		$cParticipant = ParticipantLib::getToInvite()->find(fn(Participant $e) => $e['trial']->is($eTrial));
		$this->assertEquals(2, $cParticipant->count(), 'les deux participants attendent leur invitation');

		$eParticipant = $cParticipant->first();
		$eParticipantCopy = ParticipantLib::getById($eParticipant['id'], Participant::getSelection());

		$this->assertTrue(ParticipantLib::invite($eParticipant), 'la première passe envoie');
		$this->assertFalse(ParticipantLib::invite($eParticipantCopy), 'une passe concurrente, lue avant la réservation, n\'envoie pas une seconde fois');
		$this->assertTrue(ParticipantLib::getById($eParticipant['id'])['invitedAt'] !== NULL, 'l\'invitation est datée');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$eParticipantOff = ParticipantLib::getById($cParticipant->find(fn(Participant $e) => $e->is($eParticipant) === FALSE)->first()['id'], Participant::getSelection());
		$this->assertFalse(ParticipantLib::invite($eParticipantOff), 'un groupe dont la fonction est éteinte n\'envoie rien');

	}

	public function testReachable(): void {

		$eTrial = $this->createOpenTrial();

		$this->assertTrue(ParticipantLib::getCandidates($eTrial)->offsetExists($this->eUserMember['id']), 'un membre actif avec une adresse est proposé');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);

		$eParticipant['user']['email'] = NULL;
		$this->assertFalse(ParticipantLib::invite($eParticipant), 'un compte sans adresse ne reçoit rien');

		$eParticipant['user']['email'] = 'participant@example.org';
		$eParticipant['user']['status'] = \user\User::CLOSED;
		$this->assertFalse(ParticipantLib::invite($eParticipant), 'un compte fermé ne reçoit rien');

		$this->assertEquals(NULL, ParticipantLib::getById($eParticipant['id'])['invitedAt'], 'sa ligne reste à inviter');

		$eParticipant['user']['status'] = \user\User::SUSPENDED;
		$this->assertFalse(ParticipantLib::isReachable($eParticipant['user']), 'un compte suspendu n\'est pas joignable');

	}

	public function testEntryCycle(): void {

		$eTrial = $this->createOpenTrial();

		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertTrue($eParticipant->acceptStart(), 'la saisie se commence');
		$this->assertFalse($eParticipant->acceptFinish(), 'elle ne se termine pas avant d\'avoir commencé');

		ParticipantLib::start($eParticipant);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertTrue($eParticipant->isStarted(), 'la saisie est commencée');

		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getOverall($eTrial);
		$this->assertTrue($this->save($eParticipant, $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), ['rating' => [Value::getIndex($eVariety, $eCriterion) => 4]])->ok(), 'une note est saisie');

		ParticipantLib::finish($eParticipant);
		$this->assertTrue($this->getParticipant($eTrial, $this->eUserMember)->isFinished(), 'la saisie est terminée');

		$this->assertTrue($eParticipant->assertDelete(), 'le participant quitte l\'essai');
		ParticipantLib::delete($eParticipant);

		$this->assertTrue($this->getParticipant($eTrial, $this->eUserMember)->empty(), 'il n\'y participe plus');
		$this->assertEquals(0, Value::model()->whereParticipant($eParticipant)->count(), 'sa saisie part avec lui');

	}

	public function testAnonymous(): void {

		$eTrial = $this->createOpenTrial(anonymous: TRUE);
		$this->assertTrue($eTrial['anonymous'], 'l\'essai est anonyme');

		$fw = new \FailWatch();
		$eTrial->build(['anonymous'], ['anonymous' => 0]);
		$this->assertTrue($fw->has('Trial::anonymous.started'), 'un essai lancé anonyme le reste');

		$this->setUser($this->eUserMember);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertTrue($eParticipant->isAnonymous(), 'son participant est anonyme');
		$this->assertFalse($eParticipant->acceptUpdateAnonymous(), 'et ne choisit pas de cesser de l\'être');

	}

}
?>

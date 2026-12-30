<?php
namespace trial;

/**
 * Clôturer et rouvrir un essai : l'état qui les permet, la saisie fermée à la clôture, la correction
 * de l'équipe qui reste ouverte, et la synthèse réservée à l'équipe.
 *
 * Lancement : dev/test package=trial file=Close
 */
class CloseTest extends SaisieDecorTest {

	public function testClose(): void {

		$this->setClock('2026-06-30 18:00:00');

		$eTrialDraft = $this->createTrial();

		$this->assertFalse($eTrialDraft->assertClose(), 'un essai en préparation ne se clôture pas');

		$fw = new \FailWatch();
		TrialLib::close($eTrialDraft);
		$this->assertTrue($fw->has('Trial::close.check'), 'la clôture relit l\'état');

		$eTrial = $this->createOpenTrial();
		$this->getParticipantStarted($eTrial, $this->eUserMember);
		$this->assertTrue($eTrial->assertClose());
		$this->assertFalse($eTrial->assertReopen(), 'un essai en cours ne se rouvre pas');

		$fw = new \FailWatch();
		TrialLib::close($eTrial);
		$this->assertTrue($fw->ok());

		$eTrial = TrialLib::getById($eTrial['id']);
		$this->assertTrue($eTrial->isClosed());
		$this->assertEquals('2026-06-30 18:00:00', $eTrial['closedAt'], 'la date de clôture');

		$fw = new \FailWatch();
		TrialLib::close($eTrial);
		$this->assertTrue($fw->has('Trial::close.check'), 'un essai clôturé ne se clôture pas deux fois');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$this->assertFalse($eParticipant->acceptWrite(), 'la saisie est fermée');
		$this->assertTrue($eParticipant->acceptCorrect(), 'la correction de l\'équipe reste ouverte');

		$this->assertTrue($eTrial->assertSynthesis(), 'la synthèse reste après la clôture');
		$this->assertTrue($eTrial->assertExport(), 'l\'export aussi');

		$fw = new \FailWatch();
		TrialLib::reopen($eTrial);
		$this->assertTrue($fw->ok());

		$eTrial = TrialLib::getById($eTrial['id']);
		$this->assertTrue($eTrial->isOpen(), 'l\'essai rouvert est en cours');
		$this->assertEquals(NULL, $eTrial['closedAt'], 'la date de clôture s\'efface');
		$this->assertTrue($this->getParticipant($eTrial, $this->eUserMember)->acceptWrite(), 'la saisie rouvre');
		$this->assertFalse($this->getParticipant($eTrial, $this->eUserStaff)->acceptWrite(), 'mais pas à qui ne l\'avait pas commencée');

		$fw = new \FailWatch();
		TrialLib::reopen($eTrial);
		$this->assertTrue($fw->has('Trial::reopen.check'), 'un essai en cours ne se rouvre pas');

	}

	public function testSaveDuringClose(): void {

		$eTrial = $this->createOpenTrial();
		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$eVariety = VarietyLib::getByTrial($eTrial)->first();
		$eCriterion = $this->getOverall($eTrial);
		$cCriterion = new \Collection([$eCriterion['id'] => $eCriterion]);
		$input = ['rating' => [Value::getIndex($eVariety, $eCriterion) => 4]];

		// La saisie est construite pendant que l'essai est en cours, et l'essai se clôture avant qu'elle s'écrive.
		$fw = new \FailWatch();
		$values = ValueLib::buildForVariety($eParticipant, $eVariety, $cCriterion, $input);
		$this->assertTrue($fw->ok());

		TrialLib::close(TrialLib::getById($eTrial['id']));

		ValueLib::saveForVariety($eParticipant, $eVariety, $values, FALSE);
		$this->assertTrue($fw->has('Value::trial.closed'), 'une saisie qui arrive après la clôture est refusée');
		$this->assertTrue($this->getValue($eParticipant, $eVariety, $eCriterion)->empty(), 'et rien ne s\'écrit');

		$this->assertTrue($this->save($eParticipant, $eVariety, $cCriterion, $input, corrected: TRUE)->ok(), 'la correction de l\'équipe passe encore');
		$this->assertEquals(4, $this->getValue($eParticipant, $eVariety, $eCriterion)['rating']);

		$fw = new \FailWatch();
		ParticipantVarietyLib::updateNotGrown($eParticipant, $eVariety, TRUE, FALSE);
		$this->assertTrue($fw->has('ParticipantVariety::trial.closed'), 'une déclaration « non cultivée » qui arrive après la clôture est refusée');
		$this->assertFalse(ParticipantVarietyLib::isNotGrown($eParticipant, $eVariety));
		$this->assertEquals(4, $this->getValue($eParticipant, $eVariety, $eCriterion)['rating'], 'et n\'efface rien');

	}

	public function testRights(): void {

		$eTrial = $this->createOpenTrial();

		$this->assertTrue($eTrial->assertSynthesis(), 'l\'équipe lit la synthèse d\'un essai en cours');

		$this->assertFalse($this->createTrial()->assertSynthesis(), 'un essai en préparation n\'a pas de synthèse');

		$this->setUser($this->eUserMember);
		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->assertSynthesis(), 'un membre hors de l\'équipe ne lit pas la synthèse');
		$this->assertFalse($eTrial->assertExport(), 'ni ne l\'exporte');
		$this->assertFalse($eTrial->assertClose(), 'ni ne clôture');

		$this->setUser($this->eUserOther);
		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->canRead(), 'un autre groupe ne lit pas l\'essai');

		$this->setUser($this->eUserStaff);
		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->assertClose(), 'un groupe dont la fonction est éteinte ne clôture pas');
		$this->assertFalse($eTrial->assertSynthesis(), 'ni ne lit la synthèse');

	}

}
?>

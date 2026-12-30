<?php
namespace trial;

/**
 * Qui lit et qui écrit une saisie : l'équipe du groupe, le participant, un autre participant, l'équipe
 * d'un autre groupe et un compte sans adhésion. Le droit de saisir tient à la ligne du participant,
 * pas à l'adhésion : une personne qui quitte le groupe garde sa saisie. Puis l'onglet qu'ouvre l'adresse
 * d'un essai, et ce qu'un participant n'ouvre pas une fois l'essai privé clôturé.
 *
 * Lancement : dev/test package=trial file=Rights
 */
class RightsTest extends SaisieDecorTest {

	public function testMatrix(): void {

		$eTrial = $this->createOpenTrial();

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);

		$this->setUser($this->eUserMember);
		$this->assertTrue($eParticipant->canWrite(), 'le participant écrit sa saisie');
		$this->assertTrue($eParticipant->assertDelete(), 'il quitte l\'essai');
		$this->assertFalse($eParticipant->canCorrect(), 'il ne corrige pas');

		$this->setUser($this->eUserStaff);
		$this->assertFalse($eParticipant->canWrite(), 'l\'équipe, elle-même participante, n\'écrit pas la saisie d\'un autre');
		$this->assertTrue($eParticipant->canRead(), 'l\'équipe lit la saisie');
		$this->assertTrue($eParticipant->assertCorrect(), 'l\'équipe corrige');
		$this->assertTrue($eParticipant->assertDelete(), 'l\'équipe retire un participant');

		$this->setUser($this->eUserMember);
		$eParticipantStaff = $this->getParticipant($eTrial, $this->eUserStaff);
		$this->assertFalse($eParticipantStaff->canRead(), 'un participant ne lit pas la saisie d\'un autre');

		foreach([
			[$this->eUserOther, 'l\'équipe d\'un autre groupe'],
			[$this->eUserOutside, 'un compte sans adhésion'],
			[new \user\User(), 'sans connexion'],
		] as [$eUser, $who]) {

			$this->setUser($eUser);
			$this->assertFalse($eParticipant->canRead(), $who.' ne lit pas la saisie');
			$this->assertFalse($eParticipant->canDelete(), $who.' ne retire personne');
			$this->assertFalse($eTrial->canWrite(), $who.' n\'invite personne');

		}

	}

	public function testLeftGroup(): void {

		$eTrial = $this->createOpenTrial();

		\structure\MemberLib::delete(\structure\MemberLib::getByUserAndStructure($this->eUserMember, $this->eStructureA));
		$this->setUser($this->eUserMember);

		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$this->assertTrue($eParticipant->assertWrite(), 'une personne qui quitte le groupe garde sa saisie');

	}

	public function testStarted(): void {

		$eTrial = $this->createOpenTrial();

		$this->assertFalse($eTrial->acceptCompose(), 'les variétés ne se règlent plus une fois l\'essai lancé');
		$this->assertFalse($eTrial->acceptDelete(), 'l\'essai lancé ne se supprime plus');
		$this->assertTrue($eTrial->assertInvite(), 'l\'équipe invite encore');

	}


	/**
	 * L'onglet Participants nomme les inscrits anonymes dans les résultats : il n'est qu'à l'équipe, comme le Tableau
	 * et Remarques et photos, que la page refuse par `assertSynthesis()` et que la liste des onglets ne propose pas
	 * (`page/trial.p.php`, `TrialUi::getTabs()`).
	 */
	public function testParticipantsTab(): void {

		$eTrial = $this->createOpenTrial();
		$this->getParticipant($eTrial, $this->eUserMember);

		$this->setUser($this->eUserStaff);
		$this->assertTrue(TrialLib::getById($eTrial['id'])->assertParticipants(), 'l\'équipe a l\'onglet');
		$this->assertTrue($this->openTab($eTrial, 'participants') instanceof \CommunityAction, 'l\'équipe ouvre l\'onglet');

		$this->setUser($this->eUserMember);
		$this->assertTrue(TrialLib::getById($eTrial['id'])->assertRead(), 'le membre lit l\'essai en cours');
		$this->assertFalse(TrialLib::getById($eTrial['id'])->assertParticipants(), 'un membre hors équipe n\'a pas l\'onglet');
		$this->assertTrue($this->openTab($eTrial, 'participants') instanceof \NotExistsAction, 'un membre hors équipe ne l\'ouvre pas');
		$this->assertTrue($this->openTab($eTrial, 'varieties') instanceof \CommunityAction, 'il ouvre les variétés');

	}

	/**
	 * L'adresse seule d'un essai, dans chacun de ses états : la saisie du participant tant qu'il est en cours, ses résultats une
	 * fois qu'il est clôturé, publié ou non.
	 */
	public function testHomeByState(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$this->assertHome($eTrial, $this->eUserMember, 'entry', 'en cours');

		TrialLib::close(TrialLib::getById($eTrial['id']));
		$this->assertHome($eTrial, $this->eUserMember, 'results', 'clôturé');

		TrialLib::reopen(TrialLib::getById($eTrial['id']));
		$this->assertHome($eTrial, $this->eUserMember, 'entry', 'rouvert');

		TrialLib::close(TrialLib::getById($eTrial['id']));
		$this->assertHome($eTrial, $this->eUserMember, 'results', 'clôturé de nouveau');

		$eTrialPublic = TrialLib::getById($eTrial['id']);
		$eTrialPublic['public'] = TRUE;
		TrialLib::update($eTrialPublic, ['public']);

		$this->assertTrue(TrialLib::getById($eTrial['id'])->acceptPublicRead(), 'le témoin : la case cochée sur un essai clôturé le publie');
		$this->assertHome($eTrial, $this->eUserMember, 'results', 'publié');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$this->assertHome($eTrial, $this->eUserMember, \NotExistsAction::class, 'essais éteints');

	}

	/**
	 * L'adresse seule d'un essai privé clôturé, par personne : ses résultats à qui a commencé sa saisie, même vide, la synthèse à
	 * l'équipe même participante, les variétés à un membre qui ne participe pas ou n'a pas répondu à l'invitation.
	 */
	public function testHomeByReader(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserStaff));
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertHome($eTrial, $this->eUserMember, 'varieties', 'une invitation sans réponse');

		TrialLib::reopen(TrialLib::getById($eTrial['id']));
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertHome($eTrial, $this->eUserMember, 'results', 'une saisie commencée, restée vide');
		$this->assertHome($eTrial, $this->eUserStaff, 'synthesis', 'l\'équipe, qui participe aussi');
		$this->assertHome($eTrial, $this->eUserOther, \NotAllowedAction::class, 'l\'équipe d\'un autre groupe');
		$this->assertHome($eTrial, $this->eUserOutside, \NotAllowedAction::class, 'un compte sans adhésion');

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		ParticipantLib::delete($eParticipant);
		$this->assertHome($eTrial, $this->eUserMember, 'varieties', 'un membre qui a quitté l\'essai');

	}

	public function testHomeAfterLeavingTheGroup(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertHome($eTrial, $this->eUserMember, 'results', 'le témoin : membre du groupe');

		\structure\MemberLib::delete(\structure\MemberLib::getByUserAndStructure($this->eUserMember, $this->eStructureA));
		$this->assertHome($eTrial, $this->eUserMember, \NotAllowedAction::class, 'sorti du groupe');

	}

	/**
	 * Lire ses résultats n'ouvre rien de ce que lit l'équipe, essai privé ou publié : les remarques et les photos, une
	 * section triée, le détail d'une case et l'export nomment les participants ou les comptent. L'ancienne adresse du
	 * tableau, qui mène l'équipe à l'essai, se ferme de même.
	 */
	public function testParticipantOpensNothingOfTheTeam(): void {

		foreach(['essai privé' => FALSE, 'essai publié' => TRUE] as $case => $public) {

			$eTrial = $this->closeWithResults($public);

			foreach([
				['table', \PermanentRedirectAction::class, \NotExistsAction::class],
				['byParticipant', \CommunityAction::class, \NotExistsAction::class],
				['section', \ViewAction::class, \NotAllowedAction::class],
				['detail', \ViewAction::class, \NotAllowedAction::class],
				['export', \CsvAction::class, \NotAllowedAction::class],
			] as [$tab, $expectedStaff, $expectedMember]) {

				$this->setUser($this->eUserStaff);
				$this->assertEquals($expectedStaff, get_class($this->openTab($eTrial, $tab)), $case.', le témoin : l\'équipe ouvre '.$tab);

				$this->setUser($this->eUserMember);
				$this->assertEquals($expectedMember, get_class($this->openTab($eTrial, $tab)), $case.' : le participant n\'ouvre pas '.$tab);

			}

		}

	}

	/**
	 * « Par critère » a la même adresse pour l'équipe et pour une ferme : chacune y lit sa vue, et celle d'une ferme ne porte
	 * que sa réponse et la moyenne, sans effectif ni nom, essai privé ou publié. Une ferme sans résultats ne l'ouvre pas.
	 */
	public function testByCriterionByReader(): void {

		foreach(['essai privé' => FALSE, 'essai publié' => TRUE] as $case => $public) {

			$eTrial = $this->closeWithResults($public);
			$criterionId = $this->getOverall($eTrial)['id'];
			$varietyId = $this->getVariety($eTrial, 'Variété A')['id'];

			$read = function(\user\User $eUser) use($eTrial): array {

				$this->setUser($eUser);
				$data = new \stdClass();

				return [$this->openTab($eTrial, 'byCriterion', $data), $data];

			};

			[$action, $data] = $read($this->eUserStaff);
			$this->assertTrue($action instanceof \CommunityAction, $case.' : l\'équipe ouvre sa vue');
			$this->assertEquals(['byCriterion', TRUE, TRUE], [$data->tab, isset($data->cParticipant), array_key_exists('answered', $data->cCriterion[$criterionId]['results'][$varietyId])], $case.', le témoin : la vue de l\'équipe a les participants et les effectifs');

			[$action, $data] = $read($this->eUserMember);
			$this->assertTrue($action instanceof \CommunityAction, $case.' : la ferme ouvre la sienne');
			$this->assertEquals('resultsByCriterion', $data->tab, $case.' : la vue de la ferme');
			$this->assertFalse(isset($data->cParticipant), $case.' : sans les participants');
			$this->assertEquals(['answer', 'notGrown', 'value', 'choices'], array_keys($data->cCriterion[$criterionId]['results'][$varietyId]), $case.' : sa réponse et la moyenne, rien d\'autre');

			ParticipantLib::delete($this->getParticipant($eTrial, $this->eUserMember));
			$this->assertEquals(\NotExistsAction::class, get_class($read($this->eUserMember)[0]), $case.' : un membre sans saisie ne l\'ouvre pas');
			$this->assertEquals(\NotAllowedAction::class, get_class($read($this->eUserOutside)[0]), $case.' : ni un compte hors du groupe');

		}

		$this->setUser($this->eUserStaff);

	}

	/** « Ma saisie » s'ouvre dans l'essai pour un membre, et seule pour qui a quitté le groupe, dont les onglets se ferment. */
	public function testEntryAfterLeavingTheGroup(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));

		$this->setUser($this->eUserMember);
		$data = new \stdClass();
		$action = $this->openTab($eTrial, 'entry', $data);
		$this->assertTrue($action instanceof \CommunityAction, 'membre, sa saisie est un onglet, lu : '.get_class($action));
		$this->assertEquals('entry', $data->tab);

		\structure\MemberLib::deleteInternal(\structure\MemberLib::getByUserAndStructure($this->eUserMember, $this->eStructureA));

		$this->setUser($this->eUserMember);
		$data = new \stdClass();
		$action = $this->openTab($eTrial, 'entry', $data);
		$this->assertTrue($action instanceof \ViewAction and ($action instanceof \CommunityAction) === FALSE, 'sorti du groupe, sa saisie s\'ouvre seule, lu : '.get_class($action));
		$this->assertTrue($data->eParticipant->is($this->getParticipant($eTrial, $this->eUserMember)), 'et c\'est la sienne');
		$this->assertEquals(\NotAllowedAction::class, get_class($this->openTab($eTrial, 'varieties')), 'le témoin : les autres onglets sont fermés');

		$this->setUser($this->eUserStaff);

	}

	/** Un essai clôturé où la ferme a commencé sa saisie, donc a des résultats. */
	private function closeWithResults(bool $public): Trial {

		$eTrial = $this->createOpenTrial();

		if($public) {
			$eTrial['public'] = TRUE;
			TrialLib::update($eTrial, ['public']);
		}

		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		TrialLib::close(TrialLib::getById($eTrial['id']));

		$this->assertHome($eTrial, $this->eUserMember, 'results', 'le témoin : le participant lit ses résultats');

		return TrialLib::getById($eTrial['id']);

	}

	/** L'onglet qu'ouvre l'adresse seule de l'essai, ou la classe du refus. */
	private function assertHome(Trial $eTrial, \user\User $eUser, string $expected, string $case): void {

		$this->setUser($eUser);

		$data = new \stdClass();
		$action = $this->openTab($eTrial, 'home', $data);

		$this->assertEquals($expected, ($action instanceof \CommunityAction) ? $data->tab : get_class($action), $case);

		$this->setUser($this->eUserStaff);

	}

	/** Un onglet ou un détail de l'essai ouvert par sa route, sous l'utilisateur connecté. */
	private function openTab(Trial $eTrial, string $tab, \stdClass $data = new \stdClass()): \Throwable {

		$route = match($tab) {
			'home' => '/groupe/{id}/essais/{trial@int}',
			'participants' => '/groupe/{id}/essais/{trial@int}/participants',
			'varieties' => '/groupe/{id}/essais/{trial@int}/varietes',
			'table' => '/groupe/{id}/essais/{trial@int}/tableau',
			'byCriterion' => '/groupe/{id}/essais/{trial@int}/par-critere',
			'byParticipant' => '/groupe/{id}/essais/{trial@int}/par-participant',
			'entry' => '/groupe/{id}/essais/{trial@int}/saisie',
			'section', 'detail', 'export' => $tab,
		};

		// `ConnectionLib::checkLogged()` lit l'adresse du site, qu'une requête HTTP pose et pas la ligne de commande.
		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		$_GET = in_array($tab, ['section', 'detail', 'export'], TRUE) ?
			['id' => (string)$eTrial['id'], 'variety' => (string)$this->getVariety($eTrial, 'Variété A')['id'], 'criterion' => (string)$this->getOverall($eTrial)['id']] :
			['id' => (string)$this->eStructureA['id'], 'trial' => (string)$eTrial['id']];
		$_REQUEST = $_GET;

		try {
			\Page::execute([['trial/trial', $route, [], NULL]], $data);
		} catch(\Throwable $e) {
			return $e;
		} finally {
			$_GET = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
		}

		return new \LogicException('l\'onglet '.$tab.' n\'a rien levé');

	}

}
?>

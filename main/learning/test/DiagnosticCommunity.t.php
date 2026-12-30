<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Les diagnostics de positionnement vus par l'équipe d'un réseau (planche du 2026-12-18) : l'onglet de
 * ses diagnostics, qui ne rend que ceux qu'aucune inscription ne garde, les demandes d'échange en tête,
 * chaque groupe du plus récent au plus ancien ; la fiche en panneau ; les diagnostics de la personne sur
 * la fiche de son inscription, dont l'équipe rattache l'un ; la note de l'échange échappée une fois.
 *
 * Le décor est celui de `LearningDateFixtureTest`, dans la transaction du test : le réseau G3, dont
 * `USER_ADMIN` est conseiller, propose le diagnostic par deux formations publiées.
 *
 * Lancement : dev/test package=learning file=DiagnosticCommunity
 */
class DiagnosticCommunityTest extends LearningDateFixtureTest {

	const ANSWERS_LEVEL_1 = ['Q1a' => 4, 'Q1b' => 1, 'Q1c' => 2, 'Q3' => 1, 'Q4' => [2], 'TB' => 1, 'Q7' => [1, 0, 1, 1, 1], 'VM' => 1, 'V2' => 0, 'TB2' => 1, 'Q5' => [0, 2]];

	// Le profil de la concertation, qui propose l'échange.
	const ANSWERS_CONCERTATION = ['Q1a' => 1, 'Q1b' => 2, 'Q1c' => 5, 'Q3' => 2, 'Q4' => [2, 3, 4], 'TB' => 1, 'Q7' => [2, 2, 2, 2, 2], 'VM' => 1, 'V2' => 2, 'TB2' => 1, 'QA' => [0, 0, 1, 0, 1, 0], 'V7' => 0, 'Q5' => [1, 2]];

	private int $accounts = 0;

	/**
	 * Le niveau d'une formation se pose en base, comme le fait le fichier de `migration/` : sans
	 * `build()`, aucun écran ne l'écrit.
	 */
	private function seedDiagnostic(): Course {

		[$eCourse1] = $this->seedCourse(quiz: FALSE);
		[$eCourse2] = $this->seedCourse(quiz: FALSE, first: FALSE);

		foreach([[$eCourse1, Course::LEVEL_1], [$eCourse2, Course::LEVEL_2]] as [$eCourse, $level]) {
			$eCourse['diagnostic'] = $level;
			CourseLib::update($eCourse, ['diagnostic']);
		}

		return $this->getCourse($eCourse1['id']);

	}

	private function createAccount(): \user\User {

		$this->accounts++;

		return $this->createUser('zztest.diagnostic-reseau-'.$this->accounts.'@example.org');

	}

	/**
	 * Un diagnostic du compte, fait au jour `$createdAt`, avec la demande d'échange quand `$call` le dit.
	 */
	private function createDiagnostic(\user\User $eUser, string $createdAt, array $answers = self::ANSWERS_LEVEL_1, bool $call = FALSE, \structure\Structure $eStructureCommunity = new \structure\Structure()): Diagnostic {

		$e = new Diagnostic([
			'community' => $eStructureCommunity->empty() ? $this->eStructureNetwork : $eStructureCommunity,
			'user' => $eUser,
			'step' => 'Q5',
		]);

		$fw = new \FailWatch();

		$e->build(['answers'], ['answers' => $answers]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('diagnostic refusé : '.json_encode($this->getFails($fw))));

		DiagnosticLib::create($e);

		if($call) {

			$e = DiagnosticLib::getById($e['id']);

			$fw = new \FailWatch();

			$e->build(['callPhone', 'callSlot', 'callNote'], ['callPhone' => '06 00 00 00 00', 'callSlot' => Diagnostic::MORNING, 'callNote' => '']);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('échange refusé : '.json_encode($this->getFails($fw))));

			DiagnosticLib::call($e);

		}

		// Sans `build()` : aucun écran n'écrit la date d'un diagnostic, que le test pose pour l'ordre voulu.
		$e['createdAt'] = $createdAt;
		DiagnosticLib::update($e, ['createdAt']);

		return DiagnosticLib::getById($e['id']);

	}

	/**
	 * L'inscription du compte par la page publique, qui emporte son dernier diagnostic pour le réseau.
	 */
	private function enrollPublic(Date $eDate, \user\User $eUser): DateEnrollment {

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);
		$eStructureCommunity['community'] = \structure\CommunityLib::getByStructure($eStructureCommunity);

		$e = DateEnrollmentLib::getPublicCreateElement($eDate, $eStructureCommunity, $eUser);
		$e['structure'] = new \structure\Structure();
		$e['trainee'] = DateEnrollment::FARMER;
		$e['committedAt'] = \Clock::datetime();

		$fw = new \FailWatch();
		$this->writeBefore($eDate, fn() => DateEnrollmentLib::createPublic($e));
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('inscription refusée : '.json_encode($this->getFails($fw))));

		return $this->getLine($e['id']);

	}

	/**
	 * Un compte membre du réseau sans le droit complet sur les formations, et le conseiller d'un autre
	 * réseau.
	 *
	 * @return array{0: \user\User, 1: \user\User}
	 */
	private function createOutsiders(): array {

		$eUserMember = $this->createAccount();
		$this->join($eUserMember, $this->eStructureNetwork, 'member');

		$eUserOther = $this->createAccount();
		$this->join($eUserOther, \structure\StructureLib::getById(\structure\FixtureLib::G4), 'advisor');

		return [$eUserMember, $eUserOther];

	}

	public function testList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedDiagnostic();
		$eDate = $this->createDate($eCourse, 30);

		$eUserEnrolled = $this->createAccount();
		$eDiagnosticEnrolled = $this->createDiagnostic($eUserEnrolled, '2026-12-01 10:00:00', call: FALSE);
		$this->enrollPublic($eDate, $eUserEnrolled);

		$eDiagnosticRedone = $this->createDiagnostic($eUserEnrolled, '2026-12-10 10:00:00', self::ANSWERS_CONCERTATION, call: TRUE);
		$eDiagnosticCallOld = $this->createDiagnostic($this->createAccount(), '2026-12-05 10:00:00', self::ANSWERS_CONCERTATION, call: TRUE);
		$eDiagnosticRecent = $this->createDiagnostic($this->createAccount(), '2026-12-12 10:00:00');
		$eDiagnosticOld = $this->createDiagnostic($this->createAccount(), '2026-12-02 10:00:00');
		$eDiagnosticElsewhere = $this->createDiagnostic($this->createAccount(), '2026-12-11 10:00:00', eStructureCommunity: \structure\StructureLib::getById(\structure\FixtureLib::G4));

		$this->actAs($this->eUserAdmin);

		[$action] = $this->executePage('groupe/'.$this->eStructureNetwork['id'].'/formations/diagnostics', ['id' => (string)$this->eStructureNetwork['id']], 'GET', data: $data);

		$this->assertEquals(\CommunityAction::class, $action, 'le conseiller du réseau ouvre l\'onglet');
		$this->assertEquals(
			[$eDiagnosticRedone['id'], $eDiagnosticCallOld['id'], $eDiagnosticRecent['id'], $eDiagnosticOld['id']],
			array_values($data->cDiagnostic->getIds()),
			'les demandes d\'échange en tête, chaque groupe du plus récent au plus ancien, sans le diagnostic qu\'une inscription garde ni celui d\'un autre réseau'
		);
		$this->assertFalse(in_array($eDiagnosticEnrolled['id'], $data->cDiagnostic->getIds(), TRUE), 'le diagnostic de l\'inscription sort de la liste');
		$this->assertFalse(in_array($eDiagnosticElsewhere['id'], $data->cDiagnostic->getIds(), TRUE), 'un autre réseau n\'entre pas');

		[$action] = $this->executePage('learning/diagnostic:get', ['id' => (string)$eDiagnosticRedone['id']], 'GET', data: $data);

		$this->assertEquals(\ViewAction::class, $action, 'le conseiller ouvre la fiche');
		$this->assertEquals([$eDiagnosticEnrolled['id']], array_values($data->e['cDiagnosticOther']->getIds()), 'l\'autre diagnostic de la personne');
		$this->assertTrue($data->e['eDateEnrollment']['diagnostic']->is($eDiagnosticEnrolled), 'l\'inscription faite avec l\'autre diagnostic');

		$this->executePage('formation/date/'.$eDate['id'], ['id' => (string)$eDate['id']], 'GET', data: $data);
		$this->assertTrue($data->eDate['diagnosticReadable'], 'la liste des inscrits ouvre la fiche du diagnostic au conseiller');

		[$eUserMember, $eUserOther] = $this->createOutsiders();

		foreach([$eUserMember, $eUserOther] as $eUser) {

			$this->actAs($eUser);

			[$action] = $this->executePage('groupe/'.$this->eStructureNetwork['id'].'/formations/diagnostics', ['id' => (string)$this->eStructureNetwork['id']], 'GET', data: $data);
			$this->assertTrue($action !== \CommunityAction::class, 'la liste se refuse au compte '.$eUser['email']);
			$this->assertFalse(property_exists($data, 'cDiagnostic'), 'rien n\'est lu pour le compte '.$eUser['email']);

			[$action] = $this->executePage('learning/diagnostic:get', ['id' => (string)$eDiagnosticRedone['id']], 'GET', data: $data);
			$this->assertTrue($action !== \ViewAction::class, 'la fiche se refuse au compte '.$eUser['email']);

		}

	}

	public function testAttach(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedDiagnostic();
		$eDate = $this->createDate($eCourse, 30);

		$eUser = $this->createAccount();
		$eDiagnosticFirst = $this->createDiagnostic($eUser, '2026-12-01 10:00:00');
		$eDateEnrollment = $this->enrollPublic($eDate, $eUser);

		$this->assertTrue($eDateEnrollment['diagnostic']->is($eDiagnosticFirst), 'l\'inscription emporte le premier diagnostic');

		$eDiagnosticRedone = $this->createDiagnostic($eUser, '2026-12-10 10:00:00', self::ANSWERS_CONCERTATION);
		$eDiagnosticOtherUser = $this->createDiagnostic($this->createAccount(), '2026-12-11 10:00:00');
		$eDiagnosticOtherNetwork = $this->createDiagnostic($eUser, '2026-12-12 10:00:00', eStructureCommunity: \structure\StructureLib::getById(\structure\FixtureLib::G4));

		$this->actAs($this->eUserAdmin);

		[$action] = $this->executePage('learning/dateEnrollment:get', ['id' => (string)$eDateEnrollment['id']], 'GET', data: $data);

		$this->assertEquals(\ViewAction::class, $action, 'le conseiller ouvre la fiche');
		$this->assertEquals([$eDiagnosticRedone['id'], $eDiagnosticFirst['id']], array_values($data->e['cDiagnostic']->getIds()), 'la fiche prépare les diagnostics de la personne pour le réseau, du plus récent au plus ancien, sans celui d\'un autre réseau');

		foreach([
			'un autre compte' => $eDiagnosticOtherUser,
			'un autre réseau' => $eDiagnosticOtherNetwork,
			'le diagnostic déjà rattaché' => $eDiagnosticFirst,
		] as $case => $eDiagnostic) {

			$result = $this->executePage('learning/dateEnrollment:doAttachDiagnostic', ['id' => (string)$eDateEnrollment['id'], 'diagnostic' => (string)$eDiagnostic['id']]);

			$this->assertEquals([\FailAction::class, 'DateEnrollment::diagnostic.attach'], $result, 'refusé : '.$case);
			$this->assertTrue($this->getLine($eDateEnrollment['id'])['diagnostic']->is($eDiagnosticFirst), 'rien n\'est écrit : '.$case);

		}

		[$eUserMember] = $this->createOutsiders();

		$this->actAs($eUserMember);

		[$action] = $this->executePage('learning/dateEnrollment:doAttachDiagnostic', ['id' => (string)$eDateEnrollment['id'], 'diagnostic' => (string)$eDiagnosticRedone['id']]);

		$this->assertTrue($action !== \ReloadAction::class, 'un membre sans le droit complet ne rattache rien');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['diagnostic']->is($eDiagnosticFirst), 'rien n\'est écrit par le membre');

		$this->actAs($this->eUserAdmin);

		$result = $this->executePage('learning/dateEnrollment:doAttachDiagnostic', ['id' => (string)$eDateEnrollment['id'], 'diagnostic' => (string)$eDiagnosticRedone['id']], success: $success);

		$this->assertEquals(\ReloadAction::class, $result[0], 'le conseiller rattache le diagnostic refait');
		$this->assertEquals('DateEnrollment::diagnosticAttached', $success, 'avec son message');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['diagnostic']->is($eDiagnosticRedone), 'l\'inscription garde le diagnostic refait');

		// Le plus ancien se rattache de nouveau : tout diagnostic de la personne pour le réseau le peut.
		$result = $this->executePage('learning/dateEnrollment:doAttachDiagnostic', ['id' => (string)$eDateEnrollment['id'], 'diagnostic' => (string)$eDiagnosticFirst['id']]);

		$this->assertEquals(\ReloadAction::class, $result[0], 'le conseiller rattache le plus ancien');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])['diagnostic']->is($eDiagnosticFirst), 'l\'inscription garde de nouveau le premier diagnostic');

	}

	/**
	 * La note de l'échange s'échappe une fois : une apostrophe se lit en entité une seule fois, et une
	 * balise tapée reste du texte.
	 */
	public function testCallNoteEscaped(): void {

		$eDiagnostic = new Diagnostic([
			'id' => 1,
			'answers' => self::ANSWERS_CONCERTATION,
			'callPhone' => '06 00 00 00 00',
			'callSlot' => Diagnostic::MORNING,
			'callNote' => "Je reprends l'atelier <b>volailles</b>",
			'callAt' => '2026-12-10 10:00:00',
			'createdAt' => '2026-12-10 10:00:00',
		]);

		$computed = DiagnosticLib::compute($eDiagnostic['answers']);
		$eDiagnostic['result'] = $computed['result'];
		$eDiagnostic['prerequisite'] = $computed['prerequisite'];
		DiagnosticLib::fill($eDiagnostic);

		$record = DiagnosticUi::getRecord($eDiagnostic);

		$this->assertTrue(str_contains($record, 'Je reprends l&#039;atelier &lt;b&gt;volailles&lt;/b&gt;'), 'la note échappée une fois');
		$this->assertFalse(str_contains($record, '&amp;#039;'), 'pas d\'apostrophe échappée deux fois');

	}

}
?>

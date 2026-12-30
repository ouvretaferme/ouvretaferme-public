<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Inviter dans un réseau, par un lien qui vaut pour un rôle et un sous-groupe, ou par e-mail (décidé le 2026-12-24).
 *
 * Un administrateur ne s'invite qu'à une adresse, et dans un réseau un conseiller aussi : un lien se transmet, et ferait
 * entrer dans l'équipe toute personne qui l'ouvre. La règle se joue à la création, à l'ouverture du lien et à l'entrée.
 *
 * Le panneau n'écrit rien : le lien d'un rôle et d'un sous-groupe se crée au clic qui le copie, une seule fois. Sa durée et
 * son nombre d'usages se règlent ensuite, sur un lien et sur lui seul. Une personne entrée par un lien ne compte plus parmi
 * celles qu'on attend, même si son invitation par e-mail reste sans réponse. Le bandeau d'un réseau à peupler n'invite que
 * dans un sous-groupe ouvert.
 *
 * Décor : le réseau G4, que le lecteur principal administre, et ses quatre rôles. F1, G2 et A1 sont la ferme, la formation
 * et l'AMAP témoins ; G5 est un autre réseau du même administrateur.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`). Aucun e-mail ne part : la file
 * d'envoi s'écrit dans la transaction.
 *
 * Lancement : dev/test package=structure file=InviteNetworkMember
 */
class InviteNetworkMemberTest extends CommunityRouteTest {

	use PageReplayFixture;

	/** Administre la ferme F4, qu'aucun groupe n'a : la personne qui entre par un lien. */
	const FARMER = 'decor.f4.admin@example.org';

	public function tearDown(): void {

		parent::tearDown();

		ProductionLib::deleteCache($this->getStructure(FixtureLib::F4));
		\session\SessionLib::clean();
		\user\ConnectionLib::setOnline(new \user\User());

	}

	/** Les rôles que chaque sorte de structure refuse sans adresse. L'encadrant d'un réseau n'est pas de l'équipe. */
	public function testTeamRolesNeedAnAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([
			[FixtureLib::G4, ['admin' => TRUE, 'member' => FALSE, 'advisor' => TRUE, 'supervisor' => FALSE], 'un réseau'],
			[FixtureLib::G2, ['admin' => TRUE, 'student' => FALSE], 'une formation'],
			[FixtureLib::A1, ['admin' => TRUE, 'producer' => FALSE, 'referent' => FALSE], 'une AMAP'],
			[FixtureLib::F1, ['admin' => TRUE, 'ghost' => FALSE], 'une ferme'],
		] as [$structure, $expected, $label]) {

			$eStructure = $this->getStructure($structure);

			$refused = [];

			foreach($expected as $fqn => $value) {
				$refused[$fqn] = $this->build($eStructure, RoleLib::getOne($eStructure, $fqn))->has('Invite::email.admin');
			}

			$this->assertEquals($expected, $refused, 'les rôles que '.$label.' refuse sans adresse');

		}

		// Aucune formation du décor n'a de conseiller : le rôle se pose en mémoire, avec ce que la règle lit
		$this->assertFalse($this->build($this->getStructure(FixtureLib::G2), new Role([
			'id' => 999999999,
			'fqn' => 'advisor',
			'name' => 'Conseiller',
			'admin' => FALSE,
			'sections' => Role::ALL
		]))->has('Invite::email.admin'), 'le conseiller d\'une formation garde son lien');

	}

	/** Le conseiller et l'administrateur se refusent sans adresse, l'encadrant et le producteur reçoivent leur lien. */
	public function testTeamLinkIsRefusedAtCreation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		foreach(['admin' => FALSE, 'advisor' => FALSE, 'supervisor' => TRUE, 'member' => TRUE] as $fqn => $accepted) {

			$eRole = RoleLib::getOne($eStructure, $fqn);
			$input = ['structure' => (string)$eStructure['id'], 'memberRole' => (string)$eRole['id'], 'memberSection' => ''];

			foreach([
				'structure/invite:doCreateLink' => [$input, \ViewAction::class],
				'structure/invite:doCreateMember' => [$input + ['email' => '', 'limit' => '', 'expiresAt' => ''], \RedirectAction::class]
			] as $path => [$inputPath, $action]) {

				$count = $this->countLinks($eStructure, $eRole);

				$posted = $this->postAs($path, $this->user, $inputPath);

				if($accepted) {
					$this->assertEquals([$action, $count + 1], [$posted[0], $this->countLinks($eStructure, $eRole)], $path.' crée le lien du rôle '.$fqn);
				} else {
					$this->assertEquals([\FailAction::class, ['Invite::email.admin'], 0], [$posted[0], $this->getFails($posted), $this->countLinks($eStructure, $eRole)], $path.' refuse un lien au rôle '.$fqn);
				}

			}

		}

	}

	/**
	 * Un lien de conseiller écrit avant la règle : sa page s'ouvre comme celle d'une invitation retirée, et l'entrée se
	 * refuse à qui la rejouerait. Le lien d'un encadrant est le témoin des deux.
	 */
	public function testTeamLinkOpensAndLetsInNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);

		$eInviteSupervisor = $this->create($eStructure, 'supervisor');

		$this->assertEquals($eInviteSupervisor['id'], InviteLib::getByKey($eInviteSupervisor['key'])['id'] ?? NULL, 'le lien d\'un encadrant s\'ouvre');

		foreach(['advisor', 'admin'] as $fqn) {

			$eInvite = $this->create($eStructure, $fqn);

			$this->assertTrue(InviteLib::getByKey($eInvite['key'])->empty(), 'le lien du rôle '.$fqn.' s\'ouvre comme une invitation retirée');

			$posted = $this->postAs('structure/invite:doJoin', $eUser['id'], ['key' => $eInvite['key'], 'do' => '1', 'tos' => '1', 'structureProducer' => '0']);

			$this->assertEquals([\FailAction::class, ['Invite::invalidKey']], [$posted[0], $this->getFails($posted)], 'et son envoi se refuse');

			// L'invitation déjà lue par une autre page que celle du lien : le contrôle de l'entrée la refuse à son tour
			\user\ConnectionLib::setOnline($eUser);

			$fw = new \FailWatch();
			InviteLib::validateJoin($eInvite);

			$this->assertTrue($fw->has('Invite::invalidKey'), 'le contrôle de l\'entrée refuse le lien du rôle '.$fqn);

			// L'inscription accepte sans passer par ce contrôle : l'écriture refuse seule
			$this->assertFalse(InviteLib::accept($eInvite, $eUser), 'l\'entrée ne s\'écrit pas');
			$this->assertFalse($this->isIn($eUser, $eStructure), 'et la personne n\'entre pas dans l\'équipe');

		}

		\user\ConnectionLib::setOnline($eUser);

		$this->assertTrue(InviteLib::accept($eInviteSupervisor, $eUser), 'le lien d\'un encadrant fait entrer');
		$this->assertTrue($this->isIn($eUser, $eStructure), 'et la personne est du réseau');

	}

	/** Une invitation de conseiller à une adresse fait entrer la personne qu'elle nomme. */
	public function testAdvisorEntersByAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);

		$eInvite = $this->create($eStructure, 'advisor', ['email' => self::FARMER, 'limit' => 1]);

		\user\ConnectionLib::setOnline($eUser);

		$this->assertEquals($eInvite['id'], InviteLib::getByKey($eInvite['key'])['id'] ?? NULL, 'son lien s\'ouvre');
		$this->assertTrue(InviteLib::accept($eInvite, $eUser), 'et la fait entrer');
		$this->assertTrue($this->isIn($eUser, $eStructure), 'dans l\'équipe du réseau');

	}

	/** Ouvrir le panneau n'écrit rien, le clic crée le lien du choix fait, et le même choix rend ensuite le même. */
	public function testLinkIsCreatedOnCopy(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eRole = RoleLib::getOne($eStructure, 'member');
		$eSection = $this->createSection($eStructure);

		$eInviteForm = $this->openPanel($eStructure);

		$this->assertEquals([0, []], [$this->countInvites($eStructure), $eInviteForm['cInviteLink']->getKeys()], 'ouvrir le panneau n\'écrit rien, et aucun lien n\'existe encore');
		$this->assertTrue($eInviteForm['memberRole']->is($eRole), 'le panneau s\'ouvre sur un producteur');

		$this->assertEquals(\ViewAction::class, $this->copy($eStructure, $eRole)[0], 'le clic crée le lien du réseau entier');
		$this->copy($eStructure, $eRole);
		$this->copy($eStructure, $eRole, $eSection);
		$this->copy($eStructure, $eRole, $eSection);

		$cInvite = $this->getInvites($eStructure);

		$this->assertEquals([[NULL, NULL, NULL, NULL], [$eSection['id'], NULL, NULL, NULL]], array_values($cInvite->makeArray(fn(Invite $eInvite) => [
			$eInvite['memberSection']['id'] ?? NULL, $eInvite['email'], $eInvite['limit'], $eInvite['expiresAt']
		])), 'un lien par choix, sans adresse, sans limite et sans date, deux clics n\'en faisant qu\'un');

		$cInviteLink = $this->openPanel($eStructure)['cInviteLink'];

		$this->assertEquals([$eRole['id'].'-', $eRole['id'].'-'.$eSection['id']], $cInviteLink->getKeys(), 'le panneau montre ensuite les deux, chacun sous son choix');
		$this->assertTrue(InviteLib::getLinkByStructure($eStructure)->is($cInvite->first()), 'et les collectes gardent le lien sans sous-groupe');

	}

	/** Ce que le lien refuse : un sous-groupe clos, celui d'un autre réseau, un rôle d'un autre réseau, un autre groupe. */
	public function testLinkStaysInTheNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eStructureOther = $this->getStructure($this->communitySilent);
		$eRole = RoleLib::getOne($eStructure, 'member');

		foreach([
			'un sous-groupe clos' => $this->createSection($eStructure, Section::CLOSED),
			'le sous-groupe d\'un autre réseau' => $this->createSection($eStructureOther)
		] as $label => $eSection) {

			$posted = $this->copy($eStructure, $eRole, $eSection);

			$this->assertEquals([\FailAction::class, ['Invite::memberSection.check']], [$posted[0], $this->getFails($posted)], $label.' se refuse');

		}

		$this->assertEquals(\NotExpectedAction::class, $this->copy($eStructure, RoleLib::getOne($eStructureOther, 'member'))[0], 'le rôle d\'un autre réseau se refuse');
		$this->assertEquals(0, $this->countInvites($eStructure), 'aucun refus n\'écrit de lien');

		foreach([[FixtureLib::G2, 'student', 'une formation'], [FixtureLib::A1, 'producer', 'une AMAP'], [FixtureLib::F1, 'ghost', 'une ferme']] as [$structure, $fqn, $label]) {

			$eStructureElse = $this->administrate($structure);

			$this->assertEquals([\NotExpectedAction::class, 0], [$this->copy($eStructureElse, RoleLib::getOne($eStructureElse, $fqn))[0], $this->countInvites($eStructureElse)], $label.' ne crée pas de lien par ce geste');

		}

	}

	/** Le panneau montre le lien sans limite, à défaut un lien limité encore valable, jamais un lien expiré ou épuisé. */
	public function testPanelShowsAUsableLink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setClock('2027-03-10 12:00:00');

		$eStructure = $this->getStructure($this->communitySharing);
		$combination = RoleLib::getOne($eStructure, 'member')['id'].'-';

		$this->create($eStructure, 'member', ['limit' => 2, 'used' => 2]);
		$this->create($eStructure, 'member', ['expiresAt' => '2027-03-09']);
		$this->create($eStructure, 'member', ['email' => 'zztest.g285@example.org']);

		$this->assertFalse($this->openPanel($eStructure)['cInviteLink']->offsetExists($combination), 'ni un lien épuisé, ni un lien expiré, ni une invitation à une adresse');

		$eInviteLimited = $this->create($eStructure, 'member', ['limit' => 5, 'expiresAt' => '2027-03-10']);

		$this->assertTrue($eInviteLimited->is($this->openPanel($eStructure)['cInviteLink'][$combination] ?? new Invite()), 'à défaut, le lien limité qui sert encore');

		$eInviteUnlimited = $this->create($eStructure, 'member');

		$this->assertTrue($eInviteUnlimited->is($this->openPanel($eStructure)['cInviteLink'][$combination] ?? new Invite()), 'le lien sans limite passe devant, même plus récent');

	}

	/** La durée et le nombre d'usages s'écrivent sur un lien, et le panneau comme son envoi se refusent partout ailleurs. */
	public function testLimitsBelongToALink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setClock('2027-03-10 12:00:00');

		$eStructure = $this->getStructure($this->communitySharing);
		$eInvite = $this->create($eStructure, 'member', ['used' => 3]);

		$this->assertEquals(\ViewAction::class, $this->openLimits($eInvite), 'le panneau d\'un lien s\'ouvre');

		foreach([
			[['limit' => '3', 'expiresAt' => ''], ['Invite::limit.used'], 'un nombre déjà atteint'],
			[['limit' => '', 'expiresAt' => '2027-03-09'], ['Invite::expiresAt.past'], 'une date passée'],
		] as [$input, $fails, $label]) {

			$posted = $this->postAs('structure/invite:doUpdateLimits', $this->user, ['id' => (string)$eInvite['id']] + $input);

			$this->assertEquals([\FailAction::class, $fails, [NULL, NULL]], [$posted[0], $this->getFails($posted), $this->readLimits($eInvite)], $label.' se refuse et ne s\'écrit pas');

		}

		foreach([
			[['limit' => '4', 'expiresAt' => '2027-03-10'], [4, '2027-03-10'], 'une utilisation de plus, jusqu\'à ce soir'],
			[['limit' => '', 'expiresAt' => ''], [NULL, NULL], 'puis ni limite ni date'],
		] as [$input, $expected, $label]) {

			$posted = $this->postAs('structure/invite:doUpdateLimits', $this->user, ['id' => (string)$eInvite['id']] + $input);

			$this->assertEquals([\BackAction::class, $expected], [$posted[0], $this->readLimits($eInvite)], $label);

		}

		$eStructureAmap = $this->administrate(FixtureLib::A1);

		foreach([
			[$this->create($eStructure, 'member', ['email' => 'zztest.g285@example.org']), 'une invitation à une adresse'],
			[$this->create($eStructure, 'member', ['status' => Invite::INVALID]), 'un lien retiré'],
			[$this->create($eStructureAmap, 'producer'), 'le lien d\'une AMAP'],
		] as [$eInviteElse, $label]) {

			$posted = $this->postAs('structure/invite:doUpdateLimits', $this->user, ['id' => (string)$eInviteElse['id'], 'limit' => '9', 'expiresAt' => '']);

			$this->assertEquals([\NotExpectedAction::class, \NotExpectedAction::class, [NULL, NULL]], [$this->openLimits($eInviteElse), $posted[0], $this->readLimits($eInviteElse)], $label.' se refuse à l\'ouverture comme à l\'envoi');

		}

		$posted = $this->postAs('structure/invite:doUpdateLimits', $this->getUser(self::FARMER)['id'], ['id' => (string)$eInvite['id'], 'limit' => '9', 'expiresAt' => '']);

		$this->assertEquals([\NotAllowedAction::class, [NULL, NULL]], [$posted[0], $this->readLimits($eInvite)], 'une personne étrangère au réseau ne règle rien');

	}

	/** Plusieurs adresses au même rôle et au même sous-groupe, sans date même si l'envoi en porte une. */
	public function testAddressesShareRoleAndSection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eRole = RoleLib::getOne($eStructure, 'member');
		$eSection = $this->createSection($eStructure);

		$posted = $this->invite($eStructure, $eRole, "zztest.g285.a@example.org\nzztest.g285.b@example.org", $eSection, ['audience' => 'admin', 'expiresAt' => '2020-01-01', 'limit' => '9']);

		$this->assertEquals([\RedirectAction::class, StructureUi::urlMembers($eStructure).'?success=structure%5CInvite%3A%3AcreatedCollection'], $posted, 'la page des membres s\'ouvre');
		$this->assertEquals([
			['zztest.g285.a@example.org', $eRole['id'], $eSection['id'], 1, NULL],
			['zztest.g285.b@example.org', $eRole['id'], $eSection['id'], 1, NULL]
		], $this->getAddressed($eStructure), 'une invitation par adresse, au rôle et au sous-groupe postés, sans date');

		$eRoleAdvisor = RoleLib::getOne($eStructure, 'advisor');

		$this->invite($eStructure, $eRoleAdvisor, 'zztest.g285.c@example.org');

		$this->assertEquals(['zztest.g285.c@example.org', $eRoleAdvisor['id'], NULL, 1, NULL], $this->getAddressed($eStructure)[2] ?? NULL, 'un conseiller s\'invite à son adresse');

		$eRoleAdmin = RoleLib::getOne($eStructure, 'admin');

		$this->invite($eStructure, $eRoleAdmin, 'zztest.g285.d@example.org', input: ['expiresAt' => '2020-01-01']);

		$this->assertEquals(['zztest.g285.d@example.org', $eRoleAdmin['id'], NULL, 1, NULL], $this->getAddressed($eStructure)[3] ?? NULL, 'un administrateur aussi, sans la date que seul le bureau d\'une AMAP choisit');

	}

	/** Chaque refus de l'envoi par e-mail, à son tour, et rien d'écrit. */
	public function testAddressesAreRefusedAsAWhole(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eStructureOther = $this->getStructure($this->communitySilent);
		$eRole = RoleLib::getOne($eStructure, 'member');
		$eRoleAdmin = RoleLib::getOne($eStructure, 'admin');
		$emails = 'zztest.g285.a@example.org, zztest.g285.b@example.org';

		foreach([
			[$eRole, $emails, $this->createSection($eStructure, Section::CLOSED), ['Invite::memberSection.check'], 'un sous-groupe clos'],
			[$eRole, $emails, $this->createSection($eStructureOther), ['Invite::memberSection.check'], 'le sous-groupe d\'un autre réseau'],
			[RoleLib::getOne($eStructure, 'advisor'), $emails, $this->createSection($eStructure), ['Invite::memberSection.staff'], 'un sous-groupe donné à un conseiller'],
			[$eRoleAdmin, '', new Section(), ['Invite::emails.empty'], 'un administrateur sans adresse'],
			[$eRoleAdmin, " , ,\n;", new Section(), ['Invite::emails.empty'], 'un administrateur et des virgules'],
			[$eRole, 'zztest.g285.a@example.org, zztest', new Section(), ['Invite::email.check'], 'une adresse fautive parmi deux'],
		] as [$eRolePosted, $emailsPosted, $eSection, $fails, $label]) {

			$posted = $this->invite($eStructure, $eRolePosted, $emailsPosted, $eSection);

			$this->assertEquals([\FailAction::class, $fails, 0], [$posted[0], $this->getFails($posted), $this->countInvites($eStructure)], $label.' refuse l\'envoi entier');

		}

		$this->assertEquals(\NotExpectedAction::class, $this->invite($eStructure, RoleLib::getOne($eStructureOther, 'member'), $emails)[0], 'le rôle d\'un autre réseau se refuse');
		$this->assertEquals(0, $this->countInvites($eStructure), 'et rien ne s\'écrit');

		foreach([[FixtureLib::G2, 'student', 'une formation'], [FixtureLib::F1, 'ghost', 'une ferme']] as [$structure, $fqn, $label]) {

			$eStructureElse = $this->administrate($structure);

			$this->assertEquals([\NotExpectedAction::class, 0], [$this->invite($eStructureElse, RoleLib::getOne($eStructureElse, $fqn), $emails, input: ['audience' => 'admin'])[0], $this->countInvites($eStructureElse)], $label.' n\'envoie pas par ce geste');

		}

	}

	/** Une AMAP n'écoute que son public : un rôle ou un sous-groupe posté à côté n'y change rien. */
	public function testAmapListensToItsAudienceOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->administrate(FixtureLib::A1);

		$posted = $this->invite($eStructure, RoleLib::getOne($eStructure, 'admin'), 'zztest.g285.a@example.org', $this->createSection($this->getStructure($this->communitySharing)), ['audience' => 'producer']);

		$this->assertEquals(\ReloadAction::class, $posted[0], 'l\'étape de la mise en route se recharge');
		$this->assertEquals([['zztest.g285.a@example.org', RoleLib::getOne($eStructure, 'producer')['id'], NULL, 1, NULL]], $this->getAddressed($eStructure), 'l\'adresse est invitée comme producteur, sans sous-groupe');

	}

	/** Une personne entrée par un lien : son invitation par e-mail rejoint les terminées, et le compteur baisse d'un. */
	public function testMemberIsNoLongerAwaited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->getUser(self::FARMER);

		$eInvite = $this->create($eStructure, 'member', ['email' => mb_strtoupper(self::FARMER), 'limit' => 1]);
		$eInviteOther = $this->create($eStructure, 'member', ['email' => 'zztest.g285@example.org', 'limit' => 1]);
		$eInviteLink = $this->create($eStructure, 'member');

		$this->assertEquals([[$eInviteLink['id'], $eInviteOther['id'], $eInvite['id']], [], 3], $this->readList($eStructure), 'les trois attendent');

		\user\ConnectionLib::setOnline($eUser);
		$this->assertTrue(InviteLib::accept($eInviteLink, $eUser), 'la personne entre par le lien');

		$this->assertEquals([[$eInviteLink['id'], $eInviteOther['id']], [$eInvite['id']], 1], $this->readList($eStructure), 'son invitation est terminée, le lien sert encore, et une seule personne est attendue');
		$this->assertEquals(Invite::PENDING, InviteLib::getById($eInvite['id'], ['status'])['status'], 'le lien de son e-mail la mène encore au réseau');

		// Une AMAP attend toujours un membre qu'elle invite comme producteur
		$eStructureAmap = $this->administrate(FixtureLib::A1);
		$eInviteAmap = $this->create($eStructureAmap, 'producer', ['email' => \user\UserLib::getById($this->user, ['email'])['email'], 'limit' => 1]);

		$this->assertEquals([[$eInviteAmap['id']], [], 1], $this->readList($eStructureAmap), 'une AMAP attend toujours son membre invité comme producteur');

	}

	/** Le bandeau d'un réseau où l'administrateur est seul nomme un sous-groupe où l'invitation range vraiment la personne. */
	public function testStartInvitesIntoAnOpenSection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = \user\UserLib::getById($this->user, \user\User::getSelection());

		\user\ConnectionLib::setOnline($eUser);
		$this->forgetStatics();

		// Le bandeau prend le dernier par le nom
		$sections = [$this->createSection($eStructure), $this->createSection($eStructure)];
		usort($sections, fn(Section $eSectionFirst, Section $eSectionSecond) => strcmp($eSectionFirst['name'], $eSectionSecond['name']));

		[$eSectionBefore, $eSectionLast] = $sections;

		$this->assertTrue(StructureCommunityLib::getOnboarding($eStructure, $eUser, 1)['eSection']->is($eSectionLast), 'le témoin : ouvert, le dernier sous-groupe est celui du bandeau');

		Section::model()->update($eSectionLast, ['status' => Section::CLOSED]);

		$onboarding = StructureCommunityLib::getOnboarding($eStructure, $eUser, 1);

		$this->assertEquals(StructureCommunityLib::SECTION_CREATED, $onboarding['state'], 'il reste un sous-groupe où inviter');
		$this->assertTrue($onboarding['eSection']->is($eSectionBefore), 'le dernier clos, le bandeau nomme celui d\'avant');

		Section::model()
			->whereStructure($eStructure)
			->update(['status' => Section::CLOSED]);

		$onboarding = StructureCommunityLib::getOnboarding($eStructure, $eUser, 1);

		$this->assertEquals([StructureCommunityLib::INVITE, TRUE], [$onboarding['state'], $onboarding['eSection']->empty()], 'tous clos, le bandeau invite sans en nommer aucun');

	}

	/** Une formation qui a clos toutes ses promotions vit toujours : on ne lui demande pas d'en créer une première. */
	public function testClosedPromotionsDoNotStartAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->administrate(FixtureLib::G2);
		$eUser = \user\UserLib::getById($this->user, \user\User::getSelection());

		\user\ConnectionLib::setOnline($eUser);
		$this->forgetStatics();

		$this->createSection($eStructure);

		Section::model()
			->whereStructure($eStructure)
			->update(['status' => Section::CLOSED]);

		$this->assertEquals(StructureCommunityLib::NOTHING, StructureLib::getCommunityClass($eStructure)::getOnboarding($eStructure, $eUser, 12)['state'], 'avec ses étudiants, rien à lui proposer');

		Section::model()
			->whereStructure($eStructure)
			->delete();

		$this->assertEquals(StructureCommunityLib::SECTION, StructureLib::getCommunityClass($eStructure)::getOnboarding($eStructure, $eUser, 12)['state'], 'le témoin : sans aucune promotion, elle en crée une');

	}

	/**
	 * Un étudiant s'invite dans une promotion : tant qu'aucune n'est ouverte, son rôle ne se choisit pas et mène à
	 * la création de la première. Le formateur s'invite sans elle.
	 */
	public function testStudentWaitsForAPromotion(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->administrate(FixtureLib::G2);
		$url = '/structure/section:create?structure='.$eStructure['id'];

		$read = function() use($eStructure, $url): array {

			$eInvite = $this->openPanel($eStructure);
			$document = \Dom\HTMLDocument::createFromString(new \util\FormUi()->dynamicField($eInvite, 'memberRole'), LIBXML_NOERROR);

			$closed = [];

			foreach($eInvite['cRole'] as $eRole) {
				$closed[$eRole['fqn']] = $document->querySelector('input[type="radio"][value="'.$eRole['id'].'"]')->hasAttribute('disabled');
			}

			ksort($closed);

			return [$closed, $document->querySelectorAll('a[href="'.$url.'"]')->length];

		};

		Section::model()
			->whereStructure($eStructure)
			->update(['status' => Section::CLOSED]);

		$this->assertEquals([['admin' => FALSE, 'student' => TRUE], 1], $read(), 'sans promotion ouverte');

		$this->createSection($eStructure);

		$this->assertEquals([['admin' => FALSE, 'student' => FALSE], 0], $read(), 'une promotion ouverte');

	}

	/** Les invitations en cours, les terminées, et combien de personnes ou de liens on attend encore. */
	private function readList(Structure $eStructure): array {

		$cInvite = $this->getInvites($eStructure, SORT_DESC);

		[$cInviteCurrent, $cInviteFinished] = InviteLib::splitFinished($cInvite);

		return [$cInviteCurrent->getIds(), $cInviteFinished->getIds(), InviteLib::countMembersByRoleFqn($eStructure, $eStructure->isAmap() ? 'producer' : 'member')];

	}

	private function getInvites(Structure $eStructure, int $sort = SORT_ASC): \Collection {

		return Invite::model()
			->select(Invite::getSelection())
			->whereStructure($eStructure)
			->sort(['id' => $sort])
			->getCollection();

	}

	private function countInvites(Structure $eStructure): int {
		return Invite::model()->whereStructure($eStructure)->count();
	}

	private function countLinks(Structure $eStructure, Role $eRole): int {

		return Invite::model()
			->whereStructure($eStructure)
			->whereMemberRole($eRole)
			->whereEmail(NULL)
			->count();

	}

	/** Les invitations à une adresse, dans l'ordre des adresses : adresse, rôle, sous-groupe, limite, date. */
	private function getAddressed(Structure $eStructure): array {

		return array_values($this->getInvites($eStructure)->makeArray(fn(Invite $eInvite) => [
			$eInvite['email'], $eInvite['memberRole']['id'], $eInvite['memberSection']['id'] ?? NULL, $eInvite['limit'], $eInvite['expiresAt']
		]));

	}

	private function readLimits(Invite $eInvite): array {

		$eInviteRead = Invite::model()
			->select(['limit', 'expiresAt'])
			->whereId($eInvite)
			->get();

		return [$eInviteRead['limit'], $eInviteRead['expiresAt']];

	}

	/** Le nom de chaque refus d'un envoi. */
	private function getFails(array $posted): array {
		return array_values(array_unique(array_column($posted[1], 0)));
	}

	/** « Copier », pour ce rôle et ce sous-groupe. */
	private function copy(Structure $eStructure, Role $eRole, Section $eSection = new Section()): array {

		return $this->postAs('structure/invite:doCreateLink', $this->user, [
			'structure' => (string)$eStructure['id'],
			'memberRole' => (string)$eRole['id'],
			'memberSection' => (string)($eSection['id'] ?? '')
		]);

	}

	/** « Envoyer les invitations », pour ce rôle et ce sous-groupe. */
	private function invite(Structure $eStructure, Role $eRole, string $emails, Section $eSection = new Section(), array $input = []): array {

		return $this->postAs('structure/invite:doCreateCollection', $this->user, [
			'structure' => (string)$eStructure['id'],
			'memberRole' => (string)$eRole['id'],
			'memberSection' => (string)($eSection['id'] ?? ''),
			'channel' => 'email',
			'emails' => $emails
		] + $input);

	}

	/** L'invitation que le panneau « Inviter des membres » reçoit. */
	private function openPanel(Structure $eStructure): Invite {

		$this->replayPage('structure/invite:createMember', NULL, 'GET', \user\UserLib::getById($this->user, \user\User::getSelection()), ['structure' => (string)$eStructure['id']], rethrow: TRUE);
		$this->forgetStatics();

		return $this->getElementReplayed() ?? new Invite();

	}

	/** Ce que rend l'ouverture du panneau de la durée et du nombre d'usages. */
	private function openLimits(Invite $eInvite): string {

		$action = $this->replayPage('structure/invite:updateLimits', NULL, 'GET', \user\UserLib::getById($this->user, \user\User::getSelection()), ['id' => (string)$eInvite['id']], rethrow: TRUE);
		$this->forgetStatics();

		return get_class($action);

	}

	/** Le rôle proposé sans adresse, comme le formulaire le poste. */
	private function build(Structure $eStructure, Role $eRole): \FailWatch {

		$cRole = RoleLib::getByStructure($eStructure);
		$cRole[$eRole['id']] = $eRole;

		$fw = new \FailWatch();

		new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'cRole' => $cRole,
			'cSection' => new \Collection()
		])->build(['memberRole', 'memberSection', 'email'], ['memberRole' => (string)$eRole['id'], 'memberSection' => '', 'email' => '']);

		return $fw;

	}

	/**
	 * Une invitation de membre telle que le cas la veut, lien d'un rôle de l'équipe compris.
	 */
	private function create(Structure $eStructure, string $fqn, array $values = []): Invite {

		$eInvite = new Invite($values + [
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'memberRole' => RoleLib::getOne($eStructure, $fqn),
			'email' => NULL,
			'limit' => NULL,
			'expiresAt' => NULL,
			'notifyEmail' => FALSE,
			'sendMail' => FALSE
		]);

		// Hors build(), qui refuserait un lien de l'équipe, une date passée et une adresse déjà membre : le décor pose
		// l'invitation que le cas éprouve.
		InviteLib::create($eInvite);

		// Ce que la création ne pose pas : un lien qui a déjà servi, ou une invitation retirée
		Invite::model()->update($eInvite, array_intersect_key($values, ['used' => TRUE, 'status' => TRUE]) + ['used' => 0]);

		return InviteLib::getById($eInvite['id'], Invite::getSelection());

	}

	private function createSection(Structure $eStructure, string $status = Section::OPEN): Section {

		$eSection = new Section([
			'structure' => $eStructure,
			'name' => 'zzTest '.substr(uniqid(), -8),
			'users' => []
		]);

		// Hors build(), qui jugerait le nom saisi : le sous-groupe n'est que le décor d'une invitation
		SectionLib::create($eSection);

		// Clore un sous-groupe passe par sa page : seul son état compte ici
		Section::model()->update($eSection, ['status' => $status]);

		return $eSection;

	}

	/** Le lecteur principal, administrateur de cette structure le temps du cas : le refus ne vient pas du droit. */
	private function administrate(int $structure): Structure {

		$eStructure = $this->getStructure($structure);

		// Hors build(), qui refuserait un rôle d'une autre structure : il est lu sur celle-ci
		MemberLib::create(new Member([
			'user' => new \user\User(['id' => $this->user]),
			'structure' => $eStructure,
			'role' => RoleLib::getOne($eStructure, 'admin'),
			'status' => Member::IN
		]));

		$this->forgetStatics();

		return $eStructure;

	}

	private function isIn(\user\User $eUser, Structure $eStructure): bool {

		return Member::model()
			->whereStructure($eStructure)
			->whereUser($eUser)
			->whereStatus(Member::IN)
			->exists();

	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

}
?>

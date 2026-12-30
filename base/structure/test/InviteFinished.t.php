<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Les invitations épuisées ou expirées sur les écrans communs de l'équipe d'une ferme et des membres
 * d'un groupe.
 *
 * Une invitation qui a servi autant de fois qu'elle le promettait reste PENDING jusqu'à son nettoyage
 * (`InviteLib::clean()`). Parmi les invitations en attente, elle ferait mentir le titre : elle est
 * rangée avec les invitations terminées, comme sur la page des producteurs d'une AMAP
 * (`commercialisation/amap/test/ProducerInviteFinished.t.php`). Sur une ferme, elles forment le groupe
 * replié « Invitations terminées » de l'onglet Personnes, sous les invitations en attente. Une
 * invitation expirée, que le compteur des invitations en attente écarte déjà (`applyWaiting()`), les
 * rejoint aussi : en cours, elle offrirait un lien que plus personne ne peut accepter. Elle n'empêche pas
 * d'inviter de nouveau la même adresse, et son lien n'ouvre plus d'inscription.
 *
 * Décor : la ferme STRUCTURE_SHARED et le groupe partageant G4, administrés par le lecteur principal.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`).
 *
 * Lancement : dev/test package=structure file=InviteFinished
 */
class InviteFinishedTest extends CommunityRouteTest {

	use PageReplayFixture;

	public function testFarmTeamPutsFinishedInvitesApart(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure(self::STRUCTURE_SHARED);

		$eInviteOpen = $this->createInvite($eStructure, 3);
		$eInviteFinished = $this->createInvite($eStructure, 10);
		$eInviteExpired = $this->createInvite($eStructure, 3, date('Y-m-d', \Clock::shift('- 1 day')));

		$data = $this->runTeam($eStructure);

		if($data === NULL) {
			return;
		}

		$this->assertEquals([$eInviteOpen['id']], array_values($data->cInvite->getIds()), 'l\'invitation qui sert encore n\'est pas seule en cours');
		$this->assertEquals([$eInviteFinished['id'], $eInviteExpired['id']], array_values($data->cInviteFinished->getIds()), 'l\'invitation épuisée ou expirée n\'est pas rangée à part');

	}

	public function testGroupMembersPutFinishedInvitesApart(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eInviteOpen = $this->createInvite($eStructure, 3);
		$eInviteFinished = $this->createInvite($eStructure, 10);
		$eInviteExpired = $this->createInvite($eStructure, 3, date('Y-m-d', \Clock::shift('- 1 day')));

		$data = $this->run('membres', $this->user);

		if(($data instanceof \stdClass) === FALSE) {
			$this->assertFail('la page des membres du groupe ne se rend pas : '.$data);
			return;
		}

		$this->assertEquals([$eInviteOpen['id']], array_values($data->cInvite->getIds()), 'l\'invitation qui sert encore n\'est pas seule en cours');
		$this->assertEquals([$eInviteFinished['id'], $eInviteExpired['id']], array_values($data->cInviteFinished->getIds()), 'l\'invitation épuisée ou expirée n\'est pas rangée à part');

	}

	public function testFinishedInviteLeavesItsAddressFree(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$yesterday = date('Y-m-d', \Clock::shift('- 1 day'));

		$this->createInvite($eStructure, 3, \Clock::date(), 'zztest.encours@example.org');
		$this->createInvite($eStructure, 10, NULL, 'zztest.epuisee@example.org');
		$this->createInvite($eStructure, 0, $yesterday, 'zztest.expiree@example.org');

		$this->assertTrue(str_contains($this->inviteAgain($eStructure, 'zztest.encours@example.org'), 'Invite::email.duplicate'), 'témoin : une invitation qui expire aujourd\'hui court encore');
		$this->assertTrue(str_starts_with($this->inviteAgain($eStructure, 'zztest.epuisee@example.org'), 'RedirectAction'), 'l\'adresse d\'une invitation épuisée se réinvite');
		$this->assertTrue(str_starts_with($this->inviteAgain($eStructure, 'zztest.expiree@example.org'), 'RedirectAction'), 'celle d\'une invitation expirée aussi');
		$this->assertTrue(str_contains($this->inviteAgain($eStructure, 'zztest.expiree@example.org'), 'Invite::email.duplicate'), 'et la nouvelle court à son tour');

	}

	public function testExpiredInviteOpensNoSignUp(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$eInviteOpen = $this->createInvite($eStructure, 0, \Clock::date(), 'zztest.encours@example.org');
		$eInviteExpired = $this->createInvite($eStructure, 0, date('Y-m-d', \Clock::shift('- 1 day')), 'zztest.expiree@example.org');

		$this->assertEquals('zztest.encours@example.org', $this->signUp($eInviteOpen), 'témoin : l\'inscription reprend l\'adresse d\'une invitation en cours');
		$this->assertEquals('/presentation/invitation', $this->signUp($eInviteExpired), 'une invitation expirée mène à la page qui le dit');

		$expired = 'n\'est plus valable';

		$this->assertFalse(str_contains(new InviteUi()->checkCustomer(InviteLib::getByKey($eInviteOpen['key'])), $expired), 'témoin : le lien d\'un client en cours propose de se connecter');
		$this->assertTrue(str_contains(new InviteUi()->checkCustomer(InviteLib::getByKey($eInviteExpired['key'])), $expired), 'le lien expiré d\'un client le dit');

	}

	/**
	 * Le formulaire d'invitation d'un membre, envoyé par l'administrateur du groupe : l'action rendue, et ses refus.
	 */
	private function inviteAgain(Structure $eStructure, string $email): string {

		$thrown = $this->replayPage('structure/invite', 'doCreateMember', 'POST', \user\UserLib::getById($this->user, \user\User::getSelection()), [
			'structure' => (string)$eStructure['id'],
			'memberRole' => (string)RoleLib::getOne($eStructure, 'admin')['id'],
			'memberSection' => '',
			'member' => '',
			'email' => $email,
			'limit' => '',
			'expiresAt' => ''
		]);

		$this->forgetStatics();

		return $this->describeThrown($thrown);

	}

	/**
	 * L'adresse que l'inscription ouverte par l'invitation reprend, ou celle où elle renvoie.
	 */
	private function signUp(Invite $eInvite): ?string {

		$getBefore = $_GET;
		$_GET = ['invite' => $eInvite['key']];

		$data = new \stdClass();
		$data->eUser = new \user\User();

		try {
			\user\ConnectionLib::loadSignUp($data);
			return $data->eUser['email'];
		} catch(\RedirectAction $action) {
			return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
		} finally {
			$_GET = $getBefore;
		}

	}

	/**
	 * Une invitation par lien ou à l'adresse `$email`, utilisable dix fois, déjà utilisée `$used` fois, qui expire le
	 * `$expiresAt`.
	 * Écrite sans `build()` : `used` n'est pas une propriété de formulaire, seul `InviteLib::accept()` la
	 * fait avancer, le formulaire refuserait une date d'expiration passée, et il enverrait un courriel.
	 */
	/**
	 * La clé d'une invitation sans adresse, reçue par la page de mise en route, ne se devine pas : un poste qui en essaie
	 * trop d'inconnues ne trouve plus rien par une clé. Suivre son propre lien n'use rien.
	 */
	public function testUnknownInviteKeysAreCounted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eUser = \user\UserLib::getById($this->user);
		$eInvite = $this->createInvite($this->getStructure($this->communitySharing), 3);

		\user\ThrottleLib::clear('invite-ip', getIp());

		try {

			$this->assertTrue(InviteLib::getValidByUser($eUser, $eInvite['key'])->contains(fn(Invite $e) => $e->is($eInvite)), 'une clé connue retrouve son invitation');
			$this->assertEquals(0, \user\ThrottleLib::count('invite-ip', getIp()), 'et ne compte pas comme un essai');

			for($i = 0; $i < \user\ThrottleLib::LIMIT_INVITE_IP; $i++) {
				InviteLib::getValidByUser($eUser, 'inconnue'.$i);
			}

			$this->assertEquals(\user\ThrottleLib::LIMIT_INVITE_IP, \user\ThrottleLib::count('invite-ip', getIp()), 'chaque clé inconnue compte');
			$this->assertFalse(InviteLib::getValidByUser($eUser, $eInvite['key'])->contains(fn(Invite $e) => $e->is($eInvite)), 'après trop d\'essais, une clé ne retrouve plus rien');

		} finally {
			\user\ThrottleLib::clear('invite-ip', getIp());
		}

	}

	private function createInvite(Structure $eStructure, int $used, ?string $expiresAt = NULL, ?string $email = NULL): Invite {

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			// Le lien d'un administrateur, sans adresse, ne s'ouvrirait pour personne (`Invite::requiresEmail()`)
			'memberRole' => RoleLib::getOne($eStructure, $eStructure->isCommunity() ? 'member' : 'admin'),
			'email' => $email,
			'limit' => 10,
			'notifyEmail' => FALSE
		]);

		InviteLib::create($eInvite);

		$eInvite['used'] = $used;
		$eInvite['expiresAt'] = $expiresAt;
		InviteLib::update($eInvite, ['used', 'expiresAt']);

		return $eInvite;

	}

	/**
	 * La page `/ferme/{id}/equipe` jusqu'à sa vue, dont on garde les données. `run()` ne sert que les
	 * adresses d'un groupe.
	 */
	private function runTeam(Structure $eStructure): ?\stdClass {

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		$getBefore = $_GET;
		$_GET = ['id' => (string)$eStructure['id']];

		$data = new \stdClass();
		$data->eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\Page::execute(\Route::getCompatiblePages('ferme/'.$eStructure['id'].'/equipe'), $data);
			$this->assertFail('la page de l\'équipe ne rend pas de vue');
			return NULL;
		} catch(\ViewAction $action) {
			return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
		} catch(\Action $action) {
			$this->assertFail('la page de l\'équipe rend '.get_class($action));
			return NULL;
		} finally {
			$_GET = $getBefore;
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline(new \user\User());
		}

	}

}
?>

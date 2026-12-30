<?php
namespace structure;

/**
 * Le lien d'invitation d'un réseau, celui que la mise en route donne à copier et vers lequel la page
 * publique d'une collecte envoie une ferme (`InviteLib::getLinkByStructure()`).
 *
 * Il fait entrer un membre, jamais un encadrant ni un conseiller. L'équipe peut créer pour un encadrant un lien de la même
 * forme, sans adresse ni limite, et un lien de conseiller a pu s'écrire avant que le produit le refuse : aucun des deux
 * n'est jamais rendu, même plus ancien. Une invitation expirée non plus, et un lien neuf se crée à sa place.
 *
 * Décor : le réseau G3, que le lecteur principal administre le temps de la transaction
 * (`startNetwork()`). Les invitations se créent par le formulaire de l'équipe, sauf le lien d'un conseiller, qu'il refuse.
 *
 * Lancement : dev/test package=structure file=InviteLink
 */
class InviteLinkTest extends CommunityRouteTest {

	private int $communitySharingBefore;

	public function setUp(): void {

		parent::setUp();

		$this->communitySharingBefore = $this->communitySharing;

	}

	public function tearDown(): void {

		$this->communitySharing = $this->communitySharingBefore;

		parent::tearDown();

	}

	public function testTeamLinkIsNeverServed(): void {

		if($this->assertFixtures() === FALSE or $this->startNetwork() === FALSE) {
			return;
		}

		$eInviteAdvisor = $this->createAdvisor();
		$eInviteSupervisor = $this->create('supervisor');

		$this->assertDecorPresent($eInviteAdvisor['id'] < $eInviteSupervisor['id'] and $eInviteSupervisor['email'] === NULL and $eInviteSupervisor['limit'] === NULL, 'un lien de conseiller et un d\'encadrant, sans adresse ni limite');

		$this->assertTrue($this->readStartLink()->empty(), 'la mise en route ne montre le lien ni d\'un conseiller ni d\'un encadrant');

		$eInvite = $this->createStartLink();

		$this->assertEquals('member', $this->getRole($eInvite), 'le lien créé au clic fait entrer un membre');
		$this->assertTrue($eInvite['id'] > $eInviteSupervisor['id'], 'les deux autres sont plus anciens');
		$this->assertTrue($eInvite->is($this->readStartLink()), 'la mise en route montre ensuite le lien des membres');
		$this->assertTrue($eInvite->is($this->createStartLink()), 'et un second clic rend le même');

	}

	public function testExpiredLinkIsReplaced(): void {

		if($this->assertFixtures() === FALSE or $this->startNetwork() === FALSE) {
			return;
		}

		$this->setClock('2027-03-10 12:00:00');

		$eInviteDated = $this->create('member', '2027-03-20');

		$this->setClock('2027-03-20 12:00:00');

		$this->assertTrue($eInviteDated->is($this->readStartLink()), 'le jour de son expiration, le lien sert encore');

		$this->setClock('2027-03-21 12:00:00');

		$this->assertTrue($this->readStartLink()->empty(), 'le lendemain, il n\'est plus montré');
		$this->assertFalse($eInviteDated->is($this->createStartLink()), 'et un lien neuf se crée au clic');

	}

	public function testOldestLinkIsServed(): void {

		if($this->assertFixtures() === FALSE or $this->startNetwork() === FALSE) {
			return;
		}

		$eInviteFirst = $this->create('member');
		$eInviteSecond = $this->create('member');

		$this->assertDecorPresent($eInviteFirst->is($eInviteSecond) === FALSE, 'deux liens de membre');
		$this->assertTrue($eInviteFirst->is($this->readStartLink()), 'le plus ancien des deux est rendu');

	}

	private function createAdvisor(): Invite {

		$eStructure = $this->getStructure($this->communitySharing);

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'memberRole' => RoleLib::getOne($eStructure, 'advisor'),
			'email' => NULL,
			'limit' => NULL,
			'expiresAt' => NULL,
			'notifyEmail' => FALSE,
			'sendMail' => FALSE
		]);

		// Hors build(), qui refuse un lien au conseiller d'un réseau : celui-ci s'est écrit avant la règle
		InviteLib::create($eInvite);

		return $eInvite;

	}

	/** Une invitation sans adresse ni limite, envoyée depuis le formulaire de l'équipe. */
	private function create(string $fqn, string $expiresAt = ''): Invite {

		$eStructure = $this->getStructure($this->communitySharing);

		[$action, $url] = $this->postAs('structure/invite:doCreateMember', $this->user, [
			'structure' => (string)$eStructure['id'],
			'memberRole' => (string)RoleLib::getOne($eStructure, $fqn)['id'],
			'memberSection' => '',
			'email' => '',
			'limit' => '',
			'expiresAt' => $expiresAt,
		]);

		$this->assertEquals(\RedirectAction::class, $action, 'l\'invitation « '.$fqn.' » est créée');

		return Invite::model()
			->select(['id', 'email', 'limit'])
			->whereStructure($eStructure)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/** Le lien que l'écran de la mise en route reçoit. */
	private function readStartLink(): Invite {

		$data = $this->run('', $this->user);
		$this->forgetStatics();

		return $data->eInviteLink;

	}

	/** « Créer un lien », et le lien que le bloc rendu porte. */
	private function createStartLink(): Invite {

		[$action] = $this->postAs('structure/community:doStartLink', $this->user, [
			'id' => (string)$this->communitySharing,
			'origin' => CommunityStartUi::ORIGIN_HOME,
		]);

		$this->assertEquals(\ViewAction::class, $action, 'le clic rend le lien');

		return InviteLib::getLinkByStructure($this->getStructure($this->communitySharing));

	}

	private function getRole(Invite $eInvite): string {

		return Invite::model()
			->select(['memberRole' => ['fqn']])
			->whereId($eInvite)
			->get()['memberRole']['fqn'];

	}

}
?>

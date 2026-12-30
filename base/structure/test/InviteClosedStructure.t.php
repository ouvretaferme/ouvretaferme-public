<?php
namespace structure;

/**
 * Une invitation restée en attente ne fait plus entrer dans une structure fermée.
 *
 * La fermeture coupe l'accès des adhésions présentes, mais l'adhésion qu'une invitation acceptée
 * ensuite créait naissait active, et rouvrait la structure à son invité. Seule l'AMAP refusait
 * (`Invite::acceptStructureActive()`).
 *
 * Décor : le groupe partageant G4 (`CommunityFixtureTest`), fermé dans la transaction. L'inscription
 * accepte par `accept()` sans passer par `validateJoin()` : les deux se jouent. Le compte qui
 * accepte est créé dans la transaction, sous une adresse en `example.org` où rien n'est délivré.
 * Isolation : une transaction par méthode, annulée en tearDown() (`CommunityRouteTest`).
 *
 * Lancement : dev/test package=structure file=InviteClosedStructure
 */
class InviteClosedStructureTest extends CommunityRouteTest {

	public function testAPendingInviteDoesNotJoinAClosedGroup(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$eUser = $this->createUser('zztest.invite.fermee@example.org');
		$eInvite = $this->createInvite($eStructure, 'zztest.invite.fermee@example.org');

		$this->assertTrue(InviteLib::getByKey($eInvite['key'])->acceptStructureActive(), 'témoin : l\'invitation est refusée par un groupe ouvert');

		// Hors du Lib : `StructureLib::close()` efface aussi les données du groupe, et le cas ne pèse que
		// le statut qu'il pose.
		Structure::model()->update($eStructure, ['status' => Structure::CLOSED]);

		$eInvite = InviteLib::getByKey($eInvite['key']);

		$fw = new \FailWatch();
		InviteLib::validateJoin($eInvite);
		$this->assertTrue($fw->has('Invite::structureClosed'), 'la page de l\'invitation accepte d\'entrer dans un groupe fermé');

		$fw = new \FailWatch();
		$this->assertFalse(InviteLib::accept($eInvite, $eUser), 'l\'invitation fait entrer dans un groupe fermé');
		$this->assertTrue($fw->has('Invite::structureClosed'), 'le refus ne dit pas que le groupe est fermé');
		$this->assertTrue(AlertUi::getError('Invite::structureClosed', []) !== NULL, 'le refus n\'a pas de message');

		$this->assertFalse(
			Member::model()
				->whereStructure($eStructure)
				->whereUser($eUser)
				->exists(),
			'le compte a une adhésion dans le groupe fermé'
		);

	}

	private function createUser(string $email): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => 'Invitation fermée',
			'email' => $email,
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le compte n'est que le décor d'une acceptation, ses règles sont éprouvées par le package user.
		\user\UserLib::create($eUser);

		return \user\UserLib::getById($eUser['id'], \user\User::getSelection());

	}

	private function createInvite(Structure $eStructure, string $email): Invite {

		$roles = $eStructure->getAudienceRoles();

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'memberRole' => RoleLib::getOne($eStructure, $roles['member'] ?? reset($roles)),
			'email' => $email,
			'limit' => NULL,
			'expiresAt' => NULL,
			'notifyEmail' => FALSE,
			'sendMail' => FALSE
		]);

		// Hors build(), qui vérifierait la forme de l'adresse et le doublon d'invitation : le décor pose une
		// adresse de test neuve qu'il connait.
		InviteLib::create($eInvite);

		return $eInvite;

	}

}
?>

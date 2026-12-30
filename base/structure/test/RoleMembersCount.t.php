<?php
namespace structure;

/**
 * Le nombre de personnes par rôle que la page Rôles montre sur chaque carte, en une requête
 * (`MemberLib::countByRoles()`), doit être celui que la fiche d'un rôle compte seule
 * (`MemberLib::countByRole()`), et dire 0 pour un rôle que personne n'a.
 *
 * Le décor est monté dans la transaction : deux rôles neufs sur la structure F1, l'un donné à deux
 * membres dont un sorti, l'autre à personne.
 *
 * Lancement : dev/test package=structure file=RoleMembersCount
 */
class RoleMembersCountTest extends \dev\TransactionTest {

	const STRUCTURE = FixtureLib::F1;

	protected function getTransactionModel(): \ModuleModel {
		return Member::model();
	}

	/**
	 * Les rôles se lisent dans un cache redis que l'annulation ne touche pas : relu pendant le test, il
	 * garderait les deux rôles neufs de la structure après le retour en arrière.
	 */
	public function tearDown(): void {

		parent::tearDown();

		RoleLib::deleteCache(new Structure(['id' => self::STRUCTURE]));

	}

	/**
	 * Un rôle effacé pendant qu'une adhésion le pose : l'adhésion, construite avant la suppression, relit le rôle
	 * sous verrou et ne laisse pas une personne rattachée à un rôle qui n'existe plus.
	 */
	public function testMemberRefusedOnARoleDeletedMeanwhile(): void {

		$eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure F1 du décor') === FALSE) {
			return;
		}

		// Hors build() : le test pose le rôle qu'il veut, et le nom suffit à le distinguer des rôles du décor.
		$eRole = new Role(['structure' => $eStructure, 'name' => 'Compte effacé']);
		RoleLib::create($eRole);

		// Hors build(), comme InviteLib::accept(). L'identifiant d'utilisateur est fictif, aucune contrainte de la
		// table ne le relie à user\User.
		$eMember = new Member([
			'user' => new \user\User(['id' => 900004]),
			'structure' => $eStructure,
			'role' => $eRole,
			'status' => Member::IN,
		]);

		RoleLib::delete($eRole);

		$fw = new \FailWatch();

		MemberLib::create($eMember);

		$this->assertTrue($fw->has('Member::role.check'), 'l\'adhésion est refusée');
		$this->assertTrue(Member::model()->whereStructure($eStructure)->whereUser(900004)->get()->empty(), 'personne n\'est rattaché au rôle effacé');

	}

	public function testCountsMatchTheRoleSheet(): void {

		$eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure F1 du décor') === FALSE) {
			return;
		}

		// Hors build() : le test pose les droits qu'il veut, et le nom suffit à les distinguer des rôles du décor.
		$eRoleTaken = new Role(['structure' => $eStructure, 'name' => 'Compte pris']);
		RoleLib::create($eRoleTaken);

		$eRoleEmpty = new Role(['structure' => $eStructure, 'name' => 'Compte vide']);
		RoleLib::create($eRoleEmpty);

		// Hors build(), comme InviteLib::accept() : aucun formulaire ne construit un membre. Les identifiants
		// d'utilisateur sont fictifs, aucune contrainte de la table ne les relie à user\User.
		foreach([
			900001 => Member::IN,
			900002 => Member::IN,
			900003 => Member::OUT,
		] as $userId => $status) {

			MemberLib::create(new Member([
				'user' => new \user\User(['id' => $userId]),
				'structure' => $eStructure,
				'role' => $eRoleTaken,
				'status' => $status,
			]));

		}

		$cRole = RoleLib::getByStructure($eStructure, withAdmin: FALSE);
		$counts = MemberLib::countByRoles($eStructure, $cRole);

		$this->assertEquals($cRole->getIds(), array_keys($counts), 'un compte par rôle de la liste, aucun de plus');
		$this->assertEquals(2, $counts[$eRoleTaken['id']], 'les deux membres présents, sans le membre sorti');
		$this->assertEquals(0, $counts[$eRoleEmpty['id']], 'un rôle que personne n\'a vaut 0');

		foreach($cRole as $eRole) {
			$this->assertEquals(MemberLib::countByRole($eRole), $counts[$eRole['id']], 'le compte de la fiche pour '.$eRole['name']);
		}

		$this->assertEquals([], MemberLib::countByRoles($eStructure, new \Collection()), 'une liste vide ne lance aucune requête');

	}

}
?>

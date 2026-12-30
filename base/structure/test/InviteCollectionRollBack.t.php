<?php
namespace structure;

/**
 * L'écriture tout ou rien de `InviteLib::createCollection()` : une invitation que `create()` refuse
 * fait annuler les autres par `rollBack()`.
 *
 * Décor : `InviteCollectionFixtureTest`.
 *
 * Lancement : dev/test package=structure file=InviteCollectionRollBack
 */
class InviteCollectionRollBackTest extends InviteCollectionFixtureTest {

	public function testAllOrNothing(): void {

		$eStructure = $this->getAmap();

		if($eStructure->empty()) {
			return;
		}

		$fw = new \FailWatch();

		$cInvite = InviteLib::prepareCollection($eStructure, RoleLib::getOne($eStructure, 'admin'), "zztest.ic.premiere@example.org\nzztest.ic.seconde@example.org");

		$this->assertTrue($fw->ok() and $cInvite->count() === 2, 'témoin : les deux invitations ne se préparent pas');

		// Le même code sur les deux : la seconde bute sur l'unicité de `key`, comme un code tiré deux fois.
		foreach($cInvite as $eInvite) {
			$eInvite['key'] = 'zztestic1';
		}

		try {
			InviteLib::createCollection($cInvite);
		} catch(\FailAction) {
		}

		$this->assertEquals(['Invite::duplicateKey'], array_column($fw->format(), 0), 'témoin : la seconde invitation n\'est pas refusée');
		$this->assertEquals([], $this->getInvites($eStructure), 'la première invitation reste écrite');

	}

}
?>
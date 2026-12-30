<?php
namespace amap;

/**
 * Le décor part d'une AMAP sans invitation à chaque méthode, y compris quand une passe antérieure en
 * a laissé une.
 *
 * La méthode appelle elle-même `clearInvites()`, que `setUp()` appelle avant chaque méthode du
 * paquet, et juge ce qu'il rend. L'invitation reste dans la transaction de la méthode, où le balai
 * d'une passe voisine ne la voit pas.
 */
class FixtureInviteSweepTest extends AmapFixtureTest {

	public function testClearInvitesSweepsWhatAPreviousRunLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->assertEquals([], $this->getInvites()->getIds(), 'témoin : la méthode part d\'une AMAP sans invitation');

		$this->seedInviteLink($this->getStructure($this->amap), 'admin');

		$cInvite = $this->getInvites();

		if($this->assertDecorPresent($cInvite->count() === 1, 'une invitation écrite sur l\'AMAP du décor') === FALSE) {
			return;
		}

		$eInvite = $cInvite->first();

		// Sous la marque déjà prise, où `tearDown()` ne la retirerait pas
		$this->inviteMark = $eInvite['id'];

		$swept = $this->clearInvites();

		$this->assertEquals(
			[
				$eInvite['id'] => [
					'id' => $eInvite['id'],
					'type' => \structure\Invite::MEMBER,
					'status' => \structure\Invite::PENDING,
					'used' => 0,
					'createdAt' => $eInvite['createdAt']
				]
			],
			$swept,
			'le balai rend, par son id, l\'invitation qu\'il retire, réduite à ce qui la nomme : ni adresse ni clé'
		);
		$this->assertEquals([], $this->getInvites()->getIds(), 'l\'AMAP du décor ne porte plus aucune invitation');

	}

	private function getInvites(): \Collection {

		return \structure\Invite::model()
			->select(\structure\Invite::getSelection())
			->whereStructure($this->amap)
			->getCollection(index: 'id');

	}

}
?>

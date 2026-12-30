<?php
namespace structure;

/**
 * Le panneau d'invitation d'un groupe quand le lien porte `&memberRole=` (lot AMAP C5).
 *
 * Sur une AMAP, le lien impose le rôle : titre qui le nomme, rôle en texte, champ caché
 * (`commercialisation/amap/test/Bureau.t.php`). Sur un groupe, le même paramètre ne fait que
 * présélectionner : la ligne d'une promotion, le bandeau d'accueil et l'étape de démarrage choisissent
 * un rôle, et la personne qui invite garde le choix. `Invite::isAmapRoleImposed()` décide, et la page
 * comme le panneau l'appellent : ce test la vérifie sur un groupe du décor, puis le champ que le
 * panneau poste.
 *
 * Décor : le groupe partageant G4 et son rôle `member`. Le test ne fait que lire, sans transaction.
 *
 * Lancement : dev/test package=structure file=InviteRole
 */
class InviteRoleTest extends CommunityFixtureTest {

	public function testGroupLinkPreselectsWithoutImposing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$cRole = RoleLib::getByStructure($eStructure);
		$eRole = RoleLib::getOne($eStructure, 'member');

		if($eRole->empty()) {
			$this->assertFail('le groupe « '.self::NAME_COMMUNITY_SHARING.' » ne porte pas de rôle member : le décor ne prouve rien');
			return;
		}

		$eInvite = new Invite([
			'structure' => $eStructure,
			'member' => new Member(),
			'eMemberRevoked' => new Member(),
			'email' => NULL,
			'cInviteLink' => new \Collection(),
			'type' => Invite::MEMBER,
			'cRole' => $cRole,
			'memberRole' => $eRole,
			'cSection' => new \Collection(),
			'memberSection' => new Section()
		]);

		$this->assertFalse($eInvite->isAmapRoleImposed(), 'sur un groupe, un rôle porté par le lien n\'est pas imposé');

		try {

			$panel = new InviteUi()->createMember($eInvite);

		} catch(\Throwable $e) {
			$this->assertFail('le panneau d\'invitation d\'un groupe ne se rend pas avec le rôle member présélectionné : '.$e->getMessage());
			return;
		}

		$html = $panel->body;

		$this->assertFalse(str_contains($html, 'name="memberRole" type="hidden"'), 'le rôle n\'est pas figé en champ caché');
		$this->assertEquals($cRole->count(), substr_count($html, 'name="memberRole" type="radio"'), 'chaque rôle du groupe reste proposé');
		$this->assertTrue((bool)preg_match('/<input[^>]*checked="checked"[^>]*name="memberRole" type="radio" value="'.$eRole['id'].'"/', $html), 'le rôle du lien est présélectionné');

	}

	/**
	 * Un sous-groupe d'ailleurs est refusé avec les mots du type : « sous-groupe » dans un réseau, « promotion » dans une
	 * formation.
	 */
	public function testForeignSectionIsRefusedInTheWordsOfTheType(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([
			FixtureLib::G4 => ['Ce sous-groupe n\'appartient pas à ce réseau.', 'Choisissez le sous-groupe de cette personne, sans quoi elle ne verra rien.'],
			FixtureLib::G2 => ['Cette promotion n\'appartient pas à ce groupe.', 'Choisissez la promotion de cette personne, sans quoi elle ne verra rien.']
		] as $structure => [$foreign, $required]) {

			$eStructure = $this->getStructure($structure);

			// Le rôle est lu limité à son sous-groupe, sans l'écrire : le décor n'en porte pas de tel pour les deux types.
			// Hors de l'équipe : sans adresse, un conseiller de réseau serait refusé avant qu'on regarde son sous-groupe.
			$eRole = RoleLib::getByStructure($eStructure)->find(fn(Role $eRole) => $eRole->isStaff() === FALSE)->first();
			$eRole['sections'] = Role::OWN;

			$cRole = new \Collection([$eRole['id'] => $eRole]);

			$this->assertEquals($foreign, $this->getSectionRefusal($eStructure, $cRole, $eRole, '999999999'), 'une partie qui n\'est pas la sienne, '.$eStructure['communityType']);
			$this->assertEquals($required, $this->getSectionRefusal($eStructure, $cRole, $eRole, ''), 'aucune partie choisie, '.$eStructure['communityType']);

		}

	}

	private function getSectionRefusal(Structure $eStructure, \Collection $cRole, Role $eRole, string $section): ?string {

		$eInvite = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'email' => NULL,
			'cRole' => $cRole,
			'cSection' => new \Collection()
		]);

		$fw = new \FailWatch();

		$eInvite->build(['memberRole', 'memberSection'], ['memberRole' => (string)$eRole['id'], 'memberSection' => $section]);

		foreach($fw->format() as [$name, $message]) {

			if(str_starts_with($name, 'Invite::memberSection.')) {
				return $message;
			}

		}

		return NULL;

	}

}
?>

<?php
namespace structure;

/**
 * Les e-mails de l'invitation d'un adhérent d'AMAP ne parlent pas de compte client et ne promettent
 * pas de créer un compte : une AMAP n'a pas de clients, elle a des adhérents, et le bureau ne sait pas
 * si l'adresse a déjà un compte, et ne doit pas l'apprendre. Ceux de l'invitation client d'une ferme
 * gardent leurs textes.
 *
 * Les invitations sont construites en mémoire et jamais écrites ; les structures et le compte sont
 * ceux du décor (`FixtureLib`), qui existe en dev comme en production.
 *
 * Lancement : dev/test package=structure file=InviteAmapWording
 */
class InviteAmapWordingTest extends \Test {

	/** Client du décor qui n'adhère à aucune structure, destinataire de l'e-mail d'acceptation */
	const EMAIL_USER = 'decor.sans.structure@example.org';

	public function testAmapMailsAndPanelJoin(): void {

		$eStructureAmap = $this->getStructure(FixtureLib::A1);
		$eStructureFarm = $this->getStructure(FixtureLib::F1);
		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_USER)
			->get();

		if($this->assertDecorPresent(
			$eStructureAmap->isAmap() and $eStructureFarm->isProducer() and $eUser->notEmpty(),
			'l\'AMAP A1, la ferme F1 et le compte '.self::EMAIL_USER
		) === FALSE) {
			return;
		}

		$eInviteAmap = $this->buildInvite($eStructureAmap, Invite::PENDING, 'zztest.attendu@example.org');

		[$subject, , $html] = InviteUi::getInviteCustomerMail($eInviteAmap);

		$this->assertEquals(s("{value} vous invite à la rejoindre", $eStructureAmap['name']), $subject, 'AMAP, invitation : l\'objet de l\'e-mail fait rejoindre l\'AMAP');
		$this->assertTrue(str_contains($html, s("{value} vous invite à la rejoindre sur {siteName}", encode($eStructureAmap['name']))), 'et son titre aussi');
		$this->assertTrue(str_contains($html, s("Rejoindre l'AMAP")), 'par le bouton « Rejoindre l\'AMAP »');
		$this->assertFalse(str_contains($html, s("Activer mon compte")), 'sans bouton d\'activation de compte');
		$this->assertFalse(str_contains($subject.$html, 'créer votre compte'), 'sans promettre de créer un compte');

		[$subject, , $html] = InviteUi::getAcceptCustomerMail($eInviteAmap, $eUser, FALSE);

		$this->assertEquals(s("Vous avez rejoint {value}", $eStructureAmap['name']), $subject, 'AMAP, acceptation : l\'invité a rejoint l\'AMAP');
		$this->assertFalse(str_contains($subject.$html, 'a été créé'), 'sans annoncer un compte créé');
		$this->assertFalse(str_contains($subject.$html, 'créer votre compte'), 'ni l\'invitation à en créer un');

		$eInviteFarm = $this->buildInvite($eStructureFarm, Invite::PENDING, 'zztest.attendu@example.org');

		[$subject, , $html] = InviteUi::getInviteCustomerMail($eInviteFarm);

		$this->assertEquals(s("{value} vous invite à créer votre compte client", $eStructureFarm['name']), $subject, 'ferme, invitation : l\'objet est inchangé');
		$this->assertTrue(str_contains($html, s("Activer mon compte client")), 'et son bouton aussi');

		// L'inscription neuve : un compte déjà inscrit reçoit l'e-mail de ses commandes retrouvées (`selling:CustomerInvite`)
		[$subject] = InviteUi::getAcceptCustomerMail($eInviteFarm, $eUser, TRUE);

		$this->assertEquals(s("Votre compte client {value} a été créé", $eStructureFarm['name']), $subject, 'ferme, acceptation : l\'objet est inchangé');

	}

	/**
	 * Une invitation expirée ou épuisée renvoie toujours vers qui invite, structure ou réseau, dans l'erreur
	 * levée à l'acceptation : l'invité ne sait pas toujours qui, chez lui, l'a envoyée.
	 */
	public function testExpiredOrUsedSendsBackToTheStructure(): void {

		$errors = [
			'invitation expirée' => AlertUi::getError('Invite::invalidExpired', []),
			'invitation épuisée' => AlertUi::getError('Invite::invalidLimit', [])
		];

		foreach($errors as $where => $error) {

			$sentence = $error($this->getStructure(FixtureLib::F4));

			$this->assertTrue(str_contains($sentence, "à la structure qui vous l'a envoyée"), $where.' : renvoie vers la structure');
			$this->assertFalse(str_contains($sentence, "la personne qui vous l'a envoyée"), $where.' : ne renvoie pas vers une personne');

			$sentence = $error($this->getStructure(FixtureLib::G3));

			$this->assertTrue(str_contains($sentence, "au réseau qui vous l'a envoyée"), $where.' : renvoie vers le réseau');

		}

	}

	private function buildInvite(Structure $eStructure, string $status, ?string $email): Invite {

		return new Invite([
			'id' => 1,
			'key' => 'zztestwording',
			'structure' => $eStructure,
			'type' => Invite::CUSTOMER,
			'email' => $email,
			'status' => $status,
			'expiresAt' => NULL,
			'limit' => NULL,
			'used' => 0,
		]);

	}

	private function getStructure(int $id): Structure {

		return Structure::model()
			->select(Structure::getSelection())
			->whereId($id)
			->get();

	}

}
?>

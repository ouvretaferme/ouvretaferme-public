<?php
namespace user;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../mail/test/RefusedMailFixture.php';
require_once __DIR__.'/ResetLinkFixture.php';
require_once __DIR__.'/ResetVerifyFixture.php';

/**
 * Le nouveau mot de passe choisi par le lien de l'e-mail vérifie l'adresse du compte, et lui seul : ni l'ouverture de
 * la page, ni le lien de connexion, ni un code d'un autre compte ou d'une ancienne adresse. Le lien que
 * l'administration affiche se juge dans `AdminAccount.t.php`.
 *
 * Chaque cas passe par les pages : la demande, l'e-mail enregistré, le formulaire rendu, l'envoi. Celles de
 * circuitscourts.fr se jouent dans `local\PasswordTest`. L'adresse qui change entre la lecture du compte et l'écriture
 * se juge sur `EmailLib::verify()`, dans `EmailHashTest` et, sur deux connexions, dans `EmailHashRaceTest`.
 *
 * Lancement : dev/test package=user file=ResetVerify
 */
class ResetVerifyTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;
	use \mail\RefusedMailFixture;
	use ResetLinkFixture;
	use ResetVerifyFixture;

	private User $eUserOther;

	protected function getTransactionModel(): \ModuleModel {
		return User::model();
	}

	public function setUp(): void {

		parent::setUp();

		\session\SessionLib::clean();
		ConnectionLib::setOnline(new User());

		$this->eUser = $this->createUser();
		$this->eUserOther = $this->createUser();

		$this->openMails([$this->eUser['email'], $this->eUserOther['email']]);

	}

	public function tearDown(): void {

		$this->closeMails();

		\session\SessionLib::clean();
		ConnectionLib::setOnline(new User());

		parent::tearDown();

	}

	public function testTheMailLinkVerifiesTheAddress(): void {

		$this->expectRefusedMail();

		$link = $this->request($this->eUser);

		$this->assertReset($this->reset($this->open($link)), 'le lien de l\'e-mail');
		$this->assertTrue($this->isVerified($this->eUser), 'l\'adresse est vérifiée');
		$this->assertFalse($this->isVerified($this->eUserOther), 'celle d\'un autre compte ne l\'est pas');

	}

	/** Un compte suspendu reçoit l'autre forme de l'e-mail, dont le bouton choisit le nouveau mot de passe. */
	public function testTheMailWithoutLoginLinkVerifiesTheAddress(): void {

		$this->expectRefusedMail();

		User::model()->update($this->eUser, ['status' => User::SUSPENDED]);

		$link = $this->request($this->eUser);

		$this->assertTrue(LoginLink::model()->whereUser($this->eUser)->exists() === FALSE, 'témoin : cet e-mail n\'a pas de lien de connexion');
		$this->assertReset($this->reset($this->open($link)), 'le bouton de l\'e-mail');
		$this->assertTrue($this->isVerified($this->eUser), 'l\'adresse est vérifiée');

	}

	/** Le mot de passe change sans un mot du code refusé : il ne vaut que pour l'adresse. */
	public function testAnotherCodeChangesThePasswordAlone(): void {

		$this->expectRefusedMail();

		$codeOther = $this->request($this->eUserOther)['emailHash'] ?? NULL;

		foreach([
			'le code d\'un autre compte' => ['emailHash' => $codeOther],
			'un code réécrit pour ce compte' => ['emailHash' => str_replace('userEmail:'.$this->eUserOther['id'].':', 'userEmail:'.$this->eUser['id'].':', (string)$codeOther)],
			'un code vide' => ['emailHash' => ''],
			'un code illisible' => ['emailHash' => 'nimportequoi'],
			'une liste' => ['emailHash' => [$codeOther]],
			'aucun code' => []
		] as $case => $code) {

			$this->setPassword($this->eUser, self::PASSWORD);

			// Trois demandes par heure et par adresse (`ThrottleLib::LIMIT_FORGOTTEN`)
			ThrottleLib::clear('forgotten', hash('sha256', $this->eUser['email']));

			$link = $this->request($this->eUser);
			unset($link['emailHash']);

			$input = $this->open($link);
			unset($input['emailHash']);

			$this->assertReset($this->reset($code + $input), $case);
			$this->assertFalse($this->isVerified($this->eUser), $case.' : l\'adresse n\'est pas vérifiée');
			$this->assertFalse($this->isVerified($this->eUserOther), $case.' : celle de l\'autre compte non plus');

		}

	}

	/** L'adresse change entre l'envoi et le formulaire : le lien ne vaut plus, et son code ne vaut pas pour la nouvelle. */
	public function testAFormerAddressDoesNotVerifyTheNewOne(): void {

		$this->expectRefusedMail();

		$link = $this->request($this->eUser);
		$input = $this->open($link);

		$email = 'zztest.verify.'.uniqid().'@example.org';
		$thrown = $this->replayPage('user/update', 'doEmail', 'POST', $this->reload($this->eUser), ['email' => $email, 'passwordOld' => self::PASSWORD]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'l\'adresse change : '.$this->describeThrown($thrown));

		foreach(['l\'ancienne adresse' => $this->eUser['email'], 'la nouvelle' => $email] as $case => $emailPosted) {

			$thrown = $this->reset(['email' => $emailPosted] + $input);

			$this->assertRefused(['User::invalidLinkForgot'], $thrown, $case);
			$this->assertTrue($this->hasPassword(self::PASSWORD), $case.' : le mot de passe reste');
			$this->assertFalse($this->isVerified($this->eUser), $case.' : rien n\'est vérifié');

		}

		$this->eUser = $this->reload($this->eUser);
		$this->assertEquals($email, $this->eUser['email'], 'le compte porte la nouvelle adresse');

		\mail\MailSetting::$devSendOnly = [$email];

		$inputNew = $this->open($this->request($this->eUser));

		$this->assertReset($this->reset(['emailHash' => $input['emailHash']] + $inputNew), 'le code de l\'ancienne adresse');
		$this->assertFalse($this->isVerified($this->eUser), 'le code de l\'ancienne adresse ne vérifie pas la nouvelle');

	}

	/**
	 * L'adresse change entre la lecture du compte et l'envoi : l'ancienne boite reçoit un jeton posé après le changement.
	 * Le code vient de l'adresse du destinataire, il ne prouve donc pas la nouvelle.
	 */
	public function testAMailSentToTheFormerAddressDoesNotVerifyTheNewOne(): void {

		$this->expectRefusedMail();

		$eUserAuth = UserLib::checkForgottenPasswordLink($this->eUser['email']);
		$email = 'zztest.verify.'.uniqid().'@example.org';

		// Hors build() : l'écriture d'une autre requête, sur une adresse du domaine réservé
		User::model()->update($this->eUser, ['email' => $email]);

		UserLib::sendForgottenPasswordLink($eUserAuth);

		$link = $this->getMailLink($eUserAuth['user']['email'], \Lime::getUrl().'/user/forgotten:set');

		$this->assertReset($this->reset($this->open(['email' => $email] + $link)), 'le jeton envoyé à l\'ancienne boite');
		$this->assertFalse($this->isVerified($this->eUser), 'la nouvelle adresse n\'est pas vérifiée');

	}

	public function testARefusedPasswordVerifiesNothing(): void {

		$this->expectRefusedMail();

		$input = $this->open($this->request($this->eUser));

		foreach([
			'trop court' => [['password' => 'court', 'passwordBis' => 'court'], ['UserAuth::password.length']],
			'confirmation fausse' => [['passwordBis' => self::PASSWORD], ['UserAuth::password.match']]
		] as $case => [$passwords, $fails]) {

			$this->assertRefused($fails, $this->reset($passwords + $input), $case);
			$this->assertTrue($this->hasPassword(self::PASSWORD), $case.' : le mot de passe reste');
			$this->assertFalse($this->isVerified($this->eUser), $case.' : l\'adresse n\'est pas vérifiée');

		}

		$this->assertReset($this->reset($input), 'le même formulaire, bien rempli');
		$this->assertTrue($this->isVerified($this->eUser), 'le même formulaire, bien rempli, vérifie l\'adresse');

	}

	/** Le formulaire est valable, et c'est l'écriture du mot de passe qui refuse : l'adresse attend qu'elle ait réussi. */
	public function testAPasswordThatIsNotWrittenVerifiesNothing(): void {

		$this->expectRefusedMail();

		$input = $this->open($this->request($this->eUser));
		$passwordOpenInitial = UserSetting::$passwordOpen;

		try {
			UserSetting::$passwordOpen = FALSE;
			$thrown = $this->reset($input);
		} finally {
			UserSetting::$passwordOpen = $passwordOpenInitial;
		}

		$this->assertRefused(['User::sandbox.closed'], $thrown, 'les mots de passe fermés');
		$this->assertTrue($this->hasPassword(self::PASSWORD), 'le mot de passe reste');
		$this->assertFalse($this->isVerified($this->eUser), 'l\'adresse n\'est pas vérifiée');

		$this->assertReset($this->reset($input), 'témoin : le même formulaire, une fois rouverts');
		$this->assertTrue($this->isVerified($this->eUser), 'témoin : il vérifie l\'adresse');

	}

	/** Un antivirus de messagerie ouvre les liens d'un e-mail : seul l'envoi du formulaire écrit. */
	public function testOpeningTheLinkVerifiesNothing(): void {

		$this->expectRefusedMail();

		$link = $this->request($this->eUser);

		$this->open($link);
		$input = $this->open($link);

		$this->assertFalse($this->isVerified($this->eUser), 'ouvert deux fois, le lien ne vérifie rien');
		$this->assertTrue($this->hasPassword(self::PASSWORD), 'et ne change pas le mot de passe');
		$this->assertEquals($link['emailHash'] ?? NULL, $input['emailHash'] ?? '', 'témoin : le formulaire porte le code du lien');

	}

	/** Un tiers a pu ouvrir le compte à cette adresse et en garder le mot de passe, que le lien de connexion ne change pas. */
	public function testTheLoginLinkDoesNotVerify(): void {

		$this->expectRefusedMail();

		$this->request($this->eUser);
		$link = $this->getMailLink($this->eUser['email'], \Lime::getUrl().'/user/log:loginLink');

		$thrown = $this->replayPage('user/log', 'doLoginLink', 'POST', new User(), $link);

		$this->assertTrue($thrown instanceof \RedirectAction and str_contains($this->getUrl($thrown), 'User::welcome'), 'le lien connecte : '.$this->describeThrown($thrown));
		$this->assertFalse($this->isVerified($this->eUser), 'l\'adresse n\'est pas vérifiée');

	}

	public function testAnotherOpenAccountChangesNothing(): void {

		$this->expectRefusedMail();

		$input = $this->open($this->request($this->eUser), $this->eUserOther);

		$this->assertReset($this->reset($input, $this->eUserOther), 'sous la session d\'un autre compte');
		$this->assertTrue($this->isVerified($this->eUser), 'l\'adresse du compte du lien est vérifiée');
		$this->assertFalse($this->isVerified($this->eUserOther), 'celle du compte connecté ne l\'est pas');

	}

	/** Demande un lien depuis la page, et rend ce que porte l'adresse du nouveau mot de passe dans l'e-mail reçu. */
	private function request(User $eUser): array {

		$thrown = $this->replayPage('user/forgotten', 'do', 'POST', new User(), ['email' => $eUser['email']]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le lien se demande : '.$this->describeThrown($thrown));

		return $this->getMailLink($eUser['email'], \Lime::getUrl().'/user/forgotten:set');

	}

	private function assertRefused(array $fails, \Throwable $thrown, string $case): void {
		$this->assertEquals($fails, ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [$this->describeThrown($thrown)], $case.' : le refus');
	}

}
?>

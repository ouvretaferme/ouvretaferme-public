<?php
namespace user;

/**
 * Un compte à l'adresse non vérifiée, et le nouveau mot de passe qu'il choisit depuis un lien.
 *
 * Un trait, pour les deux classes qui n'ont pas à hériter l'une de l'autre. Il vit hors d'un `.t.php`, que le lanceur
 * instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`, avec
 * `ResetLinkFixture`, et `\structure\PageReplayFixture`.
 */
trait ResetVerifyFixture {

	const PASSWORD = 'zzTestMotDePasseActuel42';

	const PASSWORD_NEW = 'zzTestMotDePasseNouveau42';

	private User $eUser;

	/** Ouvre le lien, et rend ce que le formulaire de la page enverrait. */
	private function open(array $link, User $eUserOnline = new User()): array {

		$thrown = $this->replayPage('user/forgotten', 'set', 'GET', $eUserOnline, $link);

		if($this->assertTrue($thrown instanceof \ViewAction, 'la page s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return [];
		}

		return $this->getResetInput($this->renderReplayed($thrown, 'user/forgotten', 'set'));

	}

	private function reset(array $input, User $eUserOnline = new User()): \Throwable {
		return $this->replayPage('user/forgotten', 'doReset', 'POST', $eUserOnline, $input + ['password' => self::PASSWORD_NEW, 'passwordBis' => self::PASSWORD_NEW]);
	}

	private function assertReset(\Throwable $thrown, string $case): void {

		$this->assertTrue($thrown instanceof \RedirectAction, $case.' : l\'envoi est accepté : '.$this->describeThrown($thrown));

		if($thrown instanceof \RedirectAction) {
			$this->assertEquals('/?success=user\\User::passwordReset', $this->getUrl($thrown), $case.' : il annonce le nouveau mot de passe');
		}

		$this->assertTrue($this->hasPassword(self::PASSWORD_NEW), $case.' : le mot de passe change');

	}

	private function getUrl(\RedirectAction $action): string {
		return (string)new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
	}

	private function hasPassword(string $password): bool {

		$eUserAuth = SignUpLib::getBasicAuth($this->eUser);

		return ($eUserAuth->notEmpty() and password_verify($password, $eUserAuth['password']));

	}

	private function isVerified(User $eUser): bool {
		return $this->reload($eUser)['verified'];
	}

	private function reload(User $eUser): User {

		return User::model()
			->select(User::getSelection())
			->whereId($eUser['id'])
			->get();

	}

	/** Un hachage à bas cout, que `password_verify()` lit comme les autres. Hors `build()` : le mot de passe est une constante. */
	private function setPassword(User $eUser, string $password): void {

		$eUser['auth'] = new UserAuth([
			'user' => $eUser,
			'type' => UserAuth::BASIC,
			'login' => $eUser['email'],
			'password' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])
		]);

		UserAuth::model()
			->whereUser($eUser)
			->whereType(UserAuth::BASIC)
			->delete();

		UserAuth::model()->insert($eUser['auth']);

	}

	/** Hors `build()` : le domaine réservé et `uniqid()` assurent ce qu'il vérifierait de l'adresse. */
	private function createUser(string $lastName = 'Vérification'): User {

		$eUser = new User([
			'firstName' => 'zzTest',
			'lastName' => $lastName,
			'email' => 'zztest.verify.'.uniqid().'@example.org',
			'visibility' => User::PUBLIC,
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		UserLib::create($eUser, verifiedByDefault: FALSE);

		$this->setPassword($eUser, self::PASSWORD);

		$this->assertFalse($this->isVerified($eUser), 'témoin : l\'adresse n\'est pas vérifiée au départ');

		return $this->reload($eUser);

	}

}
?>

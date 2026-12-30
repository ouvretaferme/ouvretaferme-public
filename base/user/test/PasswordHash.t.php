<?php
namespace user;

/**
 * Le condensat d'un mot de passe à la connexion : celui qui date d'un coût antérieur prend le coût du jour, et un
 * identifiant inconnu coûte le même calcul qu'un mot de passe faux.
 *
 * Lancement : dev/test package=user file=PasswordHash
 */
class PasswordHashTest extends \dev\TransactionTest {

	const PASSWORD = 'zzTestMotDePasseJuste42';

	private User $eUser;

	protected function getTransactionModel(): \ModuleModel {
		return new UserModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->eUser = new User([
			'firstName' => 'zzTest',
			'lastName' => 'Condensat',
			'email' => 'zztest.condensat.'.uniqid().'@example.org',
			'visibility' => User::PRIVATE,
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		UserLib::create($this->eUser);

		$eUserAuth = new UserAuth([
			'user' => $this->eUser,
			'type' => UserAuth::BASIC,
			'login' => $this->eUser['email'],
			'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 10])
		]);

		UserAuth::model()->insert($eUserAuth);

	}

	public function testAnOldHashIsRenewedAtLogin(): void {

		$old = $this->getHash();
		$this->assertTrue(password_needs_rehash($old, PASSWORD_DEFAULT), 'témoin : le condensat est d\'un coût antérieur');

		$this->assertTrue($this->logIn($this->eUser['email'], 'zzFaux')->empty(), 'un mot de passe faux ne connecte pas');
		$this->assertEquals($old, $this->getHash(), 'et ne change pas le condensat');

		$this->assertTrue($this->logIn($this->eUser['email'], self::PASSWORD)->notEmpty(), 'le bon mot de passe connecte');

		$new = $this->getHash();
		$this->assertFalse(password_needs_rehash($new, PASSWORD_DEFAULT), 'le condensat prend le coût du jour');
		$this->assertTrue($this->logIn($this->eUser['email'], self::PASSWORD)->notEmpty(), 'et le même mot de passe connecte encore');
		$this->assertEquals($new, $this->getHash(), 'un condensat au coût du jour ne change plus');

	}

	/** La plus courte de trois mesures de chaque côté : une réponse immédiate dirait que l'adresse n'a pas de compte. */
	public function testAnUnknownLoginTakesTheSameTime(): void {

		$this->logIn($this->eUser['email'], self::PASSWORD);

		$known = $this->measure($this->eUser['email']);
		$unknown = $this->measure('zztest.inconnu.'.uniqid().'@example.org');

		$this->assertTrue($unknown > $known / 3, 'identifiant inconnu : '.round($unknown * 1000).' ms, connu : '.round($known * 1000).' ms');

	}

	private function measure(string $login): float {

		$times = [];

		for($i = 0; $i < 3; $i++) {
			$start = microtime(TRUE);
			$this->logIn($login, 'zzFaux');
			$times[] = microtime(TRUE) - $start;
		}

		return min($times);

	}

	private function logIn(string $login, string $password): UserAuth {
		return new \ReflectionMethod(ConnectionLib::class, 'logInBasic')->invoke(NULL, $login, $password);
	}

	private function getHash(): string {

		return UserAuth::model()
			->select('password')
			->whereUser($this->eUser)
			->whereType(UserAuth::BASIC)
			->get()['password'];

	}

}
?>

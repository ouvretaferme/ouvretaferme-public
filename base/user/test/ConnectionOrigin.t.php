<?php
namespace user;

/**
 * Un envoi venu d'un autre site n'attache aucun compte à la session (`ConnectionLib::doLogIn()`). Les cookies en
 * `SameSite=Lax` n'y partent pas, donc `SessionLib::checkOrigin()` le laisse passer : sans cette garde, un site tiers
 * qui poste les identifiants de son propre compte y connecterait le visiteur.
 *
 * Tout se joue dans la transaction de `TransactionTest`, annulée après chaque cas.
 *
 * Lancement : dev/test package=user file=ConnectionOrigin
 */
class ConnectionOriginTest extends \dev\TransactionTest {

	private array $serverInitial;
	private string $methodInitial;

	private User $eUser;

	public function setUp(): void {

		$this->serverInitial = $_SERVER;
		$this->methodInitial = \Route::getRequestMethod();
		$_SERVER['HTTP_HOST'] = 'www.dev-ouvretaferme.org';

		parent::setUp();

		$this->eUser = new User([
			'firstName' => 'zzTest',
			'lastName' => 'origine',
			'email' => 'zztest.origin.'.uniqid().'@example.org',
			'visibility' => User::PRIVATE,
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		UserLib::create($this->eUser);

		\session\SessionLib::clean();
		ConnectionLib::setOnline(new User());

	}

	public function tearDown(): void {

		\session\SessionLib::clean();
		ConnectionLib::setOnline(new User());

		parent::tearDown();

		new \ReflectionProperty(\Route::class, 'requestMethod')->setValue(NULL, $this->methodInitial);
		$_SERVER = $this->serverInitial;

	}

	protected function getTransactionModel(): \ModuleModel {
		return User::model();
	}

	public function testForeignOriginAttachesNoAccount(): void {

		$this->post('https://autre.example');

		$this->assertFalse(ConnectionLib::logInUser($this->eUser), 'un envoi d\'un autre site ne connecte pas');
		$this->assertFalse(\session\SessionLib::exists('user'), 'et la session ne porte aucun compte');

	}

	public function testOpaqueOriginAttachesNoAccount(): void {

		$this->post('null');

		$this->assertFalse(ConnectionLib::logInUser($this->eUser), 'une origine opaque ne connecte pas');

	}

	/**
	 * L'entrée depuis une autre instance nomme l'origine de celle-ci : elle seule connecte, et une autre reste refusée.
	 */
	public function testOnlyTheExpectedOriginLogsIn(): void {

		$expected = 'https://www.ouvretaferme.org';

		foreach(['https://autre.example', $expected.'.example', 'null'] as $origin) {

			$this->post($origin);

			$this->assertFalse(RemoteLoginLib::logIn($this->eUser, $expected), 'l\'origine '.$origin.' ne connecte pas');
			$this->assertFalse(\session\SessionLib::exists('user'), 'et la session ne porte aucun compte');

		}

		$this->post($expected);

		$this->assertFalse(ConnectionLib::logInUser($this->eUser), 'l\'origine de l\'autre instance ne connecte pas une connexion qui ne la nomme pas');
		$this->assertTrue(RemoteLoginLib::logIn($this->eUser, $expected), 'l\'origine attendue connecte');
		$this->assertEquals($this->eUser['id'], \session\SessionLib::get('user'));

	}

	public function testOwnOriginLogsIn(): void {

		$this->post('https://'.$_SERVER['HTTP_HOST']);

		$this->assertTrue(ConnectionLib::logInUser($this->eUser), 'un envoi du site connecte');
		$this->assertEquals($this->eUser['id'], \session\SessionLib::get('user'));

	}

	public function testNoOriginLogsIn(): void {

		$this->post(NULL);

		$this->assertTrue(ConnectionLib::logInUser($this->eUser), 'sans origine, hors navigateur, la connexion reste ouverte');

	}

	private function post(?string $origin): void {

		new \ReflectionProperty(\Route::class, 'requestMethod')->setValue(NULL, 'POST');

		if($origin === NULL) {
			unset($_SERVER['HTTP_ORIGIN']);
		} else {
			$_SERVER['HTTP_ORIGIN'] = $origin;
		}

	}

}
?>

<?php
namespace user;

/**
 * Le code de campagne d'un lien de création de compte (`/inscription/producteur?source=c4c`) : la page le lit,
 * le formulaire le renvoie, et la création du compte l'écrit, jamais ensuite. Un code mal formé s'ignore sans
 * refuser l'inscription (`User::filterSource()`).
 *
 * L'inscription se joue par sa vraie page, dans la transaction de `TransactionTest`, comme `SignUpRedirectTest`.
 * Le plafond des inscriptions d'un poste vit dans Redis, hors transaction : chaque cas part d'un compteur vide et
 * l'efface en sortant, sur une adresse IP de test (TEST-NET-3).
 *
 * Lancement : dev/test package=user file=SignUpSource
 */
class SignUpSourceTest extends \dev\TransactionTest {

	const IP = '203.0.113.78';

	private array $serverInitial;
	private array $getInitial;
	private array $postInitial;
	private array $requestInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new UserModel();
	}

	public function setUp(): void {

		$this->serverInitial = $_SERVER;
		$this->getInitial = $_GET;
		$this->postInitial = $_POST;
		$this->requestInitial = $_REQUEST;

		$_SERVER['REMOTE_ADDR'] = self::IP;

		ThrottleLib::clear('sign-up-ip', self::IP);

		parent::setUp();

		ConnectionLib::setOnline(new User());

	}

	public function tearDown(): void {

		ThrottleLib::clear('sign-up-ip', self::IP);

		\session\SessionLib::clean();
		ConnectionLib::setOnline(new User());

		parent::tearDown();

		$_SERVER = $this->serverInitial;
		$_GET = $this->getInitial;
		$_POST = $this->postInitial;
		$_REQUEST = $this->requestInitial;

	}

	/**
	 * La forme acceptée : lettres, chiffres et tirets, dans la longueur du schéma, rangée en minuscules. Le reste
	 * vaut NULL, sans erreur.
	 */
	public function testFilter(): void {

		$this->assertEquals('c4c', User::filterSource('c4c'), 'un code bien formé se garde');
		$this->assertEquals('c4c-newsletter', User::filterSource('C4C-Newsletter'), 'en minuscules');
		$this->assertEquals(str_repeat('a', 30), User::filterSource(str_repeat('a', 30)), 'trente caractères au plus');

		foreach([
			'vide' => '',
			'trop long' => str_repeat('a', 31),
			'une espace' => 'c4c newsletter',
			'un souligné' => 'c4c_newsletter',
			'une balise' => '<b>c4c</b>',
			'un accent' => 'c4c-épargne',
			'une liste' => ['c4c'],
			'absent' => NULL,
		] as $label => $value) {
			$this->assertEquals(NULL, User::filterSource($value), $label.', le code s\'ignore');
		}

	}

	/**
	 * Chaque variante de `/inscription` lit le code de l'adresse, et le choix du rôle le garde.
	 */
	public function testThePageReadsTheSource(): void {

		foreach(['/inscription', '/inscription/client', '/inscription/producteur', '/inscription/accompagnement', '/inscription/formation'] as $page) {

			$data = $this->open($page, ['source' => 'C4C']);
			$this->assertEquals('c4c', $data->source, $page.' lit le code de l\'adresse');

			$data = $this->open($page, ['source' => 'c4c<script>']);
			$this->assertEquals(NULL, $data->source, $page.' ignore un code mal formé');

		}

		$data = $this->open('/inscription/producteur', ['source' => 'c4c']);
		$this->assertTrue($data->eUser['roleProducer'], 'le lien présélectionne le rôle de producteur');

		$url = new \main\HomeUi()->getSignUpRoleUrl('/inscription/producteur', new \structure\Invite(), 'c4c');
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
		$this->assertEquals('/inscription/producteur', strtok($url, '?'), 'le choix du rôle mène à sa page');
		$this->assertEquals('c4c', $query['source'] ?? NULL, 'et garde le code');

		$this->assertEquals('/inscription/producteur', new \main\HomeUi()->getSignUpRoleUrl('/inscription/producteur', new \structure\Invite()), 'sans code, l\'adresse reste nue');

	}

	/**
	 * La création du compte écrit le code posté, l'ignore mal formé, et laisse NULL sans code.
	 */
	public function testTheSignUpWritesTheSource(): void {

		$cases = [
			'code bien formé' => ['/inscription/producteur', 'c4c', 'c4c'],
			'code en majuscules' => ['/inscription', 'C4C-Salon', 'c4c-salon'],
			'code mal formé' => ['/inscription/producteur', 'c4c newsletter<script>', NULL],
			'sans code' => ['/inscription/producteur', NULL, NULL],
		];

		foreach($cases as $label => [$page, $posted, $expected]) {

			$email = 'zztest.source.'.uniqid().'@example.org';

			$result = $this->signUp($page, $email, $posted);
			$this->assertTrue(str_starts_with($result, \Lime::getHostUrl()), $label.', le compte se crée : '.$result);

			$eUser = User::model()
				->select(['id', 'source', 'roleProducer'])
				->whereEmail($email)
				->get();

			$this->assertTrue($eUser->notEmpty(), $label.', le compte existe');
			$this->assertEquals($expected, $eUser['source'], $label);

		}

	}

	/** Les données qu'une variante de `/inscription` prépare pour la vue. */
	private function open(string $page, array $get): \stdClass {

		$_GET = $get;
		$_POST = [];
		$_REQUEST = $get;

		ConnectionLib::setOnline(new User());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		$data = new \stdClass();

		try {
			\Page::execute([['user/signUp', $page, [], NULL]], $data);
		} catch(\ViewAction) {
			return $data;
		} finally {
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

		throw new \Exception($page.' ne rend pas sa vue');

	}

	/** Une inscription par sa page, et l'adresse où elle envoie. */
	private function signUp(string $page, string $email, ?string $source): string {

		$password = bin2hex(random_bytes(12));

		$_GET = [];
		$_POST = [
			'type' => User::PRIVATE,
			'firstName' => 'zzTest',
			'lastName' => 'Source',
			'email' => $email,
			'deliveryCountry' => CountryLib::getByCode('FR')['id'],
			'password' => $password,
			'passwordBis' => $password,
			'tos' => '1'
		] + (($source === NULL) ? [] : ['source' => $source]);
		$_REQUEST = $_POST;

		ConnectionLib::setOnline(new User());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		try {
			\Page::execute([['user/signUp', $page, [], NULL]], new \stdClass());
		} catch(\RedirectAction $action) {
			return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return 'refus '.(is_string($fail) ? $fail : implode(', ', array_column($fail->format(), 0)));
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			$requestMethod->setValue(NULL, $requestMethodInitial);
			ThrottleLib::clear('sign-up-ip', self::IP);
		}

		return 'aucune action';

	}

}
?>

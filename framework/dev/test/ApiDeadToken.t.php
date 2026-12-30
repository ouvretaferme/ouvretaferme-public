<?php
namespace dev;

/**
 * Un jeton qui n'ouvre plus l'API (`\api\AccessToken::acceptApi()`) n'use le quota de personne.
 *
 * Son refus se compte sur l'adresse qui l'envoie, comme une authentification manquée, et garde sa ligne au journal jusqu'à
 * `\api\ApiSetting::RATE_LIMIT_LOG_DAY` par jour, à part des refus de quota. Une clé valable qui se trompe d'adresse ou de
 * version compte sur son quota, et son poste n'est pas freiné.
 *
 * Un refus qui précède la route se joue par `\api\ApiSetting::$devAccessToken`, qui rend la clé telle que l'API la relit : ces
 * cas n'ont pas besoin de la paire RSA du serveur. Sur une route connue, le jeton est signé par elle et passe par le vrai
 * `getAuthorization()`. Le quota ne compte rien en dev : `\api\ApiSetting::$rateLimitActive` prend la valeur de la
 * production.
 *
 * Lancement : dev/test package=dev file=ApiDeadToken
 */
class ApiDeadTokenTest extends ApiTest {

	const ROUTE = 'devDeadTokenProbe';

	const DAY = '2026-06-15';

	const IP = '203.0.113.79';
	const IP_OTHER = '203.0.113.80';

	/** Les refus qui tombent avant que la validité du jeton soit jugée : la version, la route et le statut rendu */
	const REFUSALS = [
		'route inconnue' => [self::VERSION, 'devRouteThatDoesNotExist', 404],
		'version inconnue' => ['9.9', self::ROUTE, 400],
		'route vide' => [self::VERSION, '', 400],
	];

	const SERVED = [self::VERSION, self::ROUTE];

	private array $serverInitial;
	private ?\Closure $devAccessTokenInitial;
	private ?\Closure $dayLimitResolverInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \api\LogModel();
	}

	/** Le plafond du jour que l'application branche lit l'offre de la structure : celui du cadriciel suffit aux cas. */
	public function setUp(): void {

		// Avant le parent : `tearDown()` les rend aussi quand il lève
		$this->serverInitial = $_SERVER;
		$this->devAccessTokenInitial = \api\ApiSetting::$devAccessToken;
		$this->dayLimitResolverInitial = new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->getValue();

		parent::setUp();

		\api\ApiSetting::$rateLimitActive = TRUE;
		\api\ApiSetting::setDayLimitResolver(fn(int $reference): int => \api\ApiSetting::RATE_LIMIT_DAY);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['HTTP_HOST'] = 'dev-ouvretaferme.org';
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
		$_SERVER['REMOTE_ADDR'] = self::IP;

		$this->setProbeRoute(TRUE);
		$this->setClock(self::DAY.' 18:00:00');

	}

	public function tearDown(): void {

		$this->setProbeRoute(FALSE);

		new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->setValue(NULL, $this->dayLimitResolverInitial);
		\api\ApiSetting::$rateLimitActive = FALSE;
		\api\ApiSetting::$devAccessToken = $this->devAccessTokenInitial;

		$_SERVER = $this->serverInitial;

		parent::tearDown();

	}

	public function testALiveTokenWithAWrongAddressUsesItsQuota(): void {

		$tokens = [
			'une clé' => $this->createKey(),
			'une application tierce' => $this->createToken($this->createClient()),
			'une application officielle' => $this->createToken($this->createClient(isOfficial: TRUE)),
		];

		foreach($tokens as $label => $eAccessToken) {
			$this->assertRefusals($eAccessToken, $label, quota: 1, address: 0);
		}

	}

	/** Le départ d'un membre révoque les clés qu'il a créées pour la structure. */
	public function testARevokedKeyUsesNoQuota(): void {

		$eAccessToken = $this->createKey();
		\api\AccessTokenLib::revokeByUserAndReference($eAccessToken['user'], $eAccessToken['reference']);

		$this->assertRefusals($eAccessToken, 'clé révoquée', quota: 0, address: 1);

	}

	public function testAnExpiredKeyUsesNoQuota(): void {
		$this->assertRefusals($this->createKey('-1 hour'), 'clé expirée', quota: 0, address: 1);
	}

	public function testATokenOfAWithdrawnApplicationUsesNoQuota(): void {

		$eClient = $this->createClient();
		$eAccessToken = $this->createToken($eClient);
		\api\ClientLib::disable($eClient);

		$this->assertRefusals($eAccessToken, 'application retirée', quota: 0, address: 1);

	}

	/** Un échange commencé avant la désactivation laisse un jeton que la révocation n'a pas vu. */
	public function testATokenBornDuringTheDisablingUsesNoQuota(): void {

		$eAccessToken = $this->createToken($this->createClient(status: \api\Client::DISABLED));

		$this->assertRefusals($eAccessToken, 'application désactivée', quota: 0, address: 1);

	}

	/** Le quota d'une application officielle est celui de sa personne. */
	public function testADeadOfficialTokenUsesNoQuota(): void {

		$eAccessToken = $this->createToken($this->createClient(isOfficial: TRUE));
		\api\AccessTokenLib::revokeOfficialByUsers([$eAccessToken['user']]);

		$this->assertRefusals($eAccessToken, 'jeton officiel révoqué', quota: 0, address: 1);
		$this->assertRefusals($this->createToken($this->createClient(isOfficial: TRUE), '-1 hour'), 'jeton officiel expiré', quota: 0, address: 1);

	}

	/** Le jeton d'un agent, valable pour `/mcp`, n'ouvre aucune route de l'API. */
	public function testAnAgentTokenUsesNoQuota(): void {
		$this->assertRefusals($this->createToken($this->createClient(isDynamic: TRUE)), 'jeton d\'agent', quota: 0, address: 1);
	}

	/** Contrôle du cas suivant : un jeton que le test signe ouvre la route, et son appel compte une fois. */
	public function testASignedLiveKeyIsServed(): void {

		$eAccessToken = $this->createKey();

		$this->assertSigned($eAccessToken, $this->sign($eAccessToken), 'clé valable', status: 200, quota: 1, log: 1, address: 0);

	}

	/** Le jeton d'un agent, encore valable, est refusé comme un jeton mort : la structure lit l'appel au journal. */
	public function testASignedAgentTokenUsesNoQuota(): void {

		$eAccessToken = $this->createToken($this->createClient(isDynamic: TRUE));

		$this->assertSigned($eAccessToken, $this->sign($eAccessToken), 'jeton d\'agent', status: 401, quota: 0, log: 1, address: 1);

	}

	/** La bibliothèque OAuth accepte le jeton, que rien n'a révoqué : seule l'application est désactivée. */
	public function testASignedTokenOfADisabledApplicationIsRefused(): void {

		$eClient = $this->createClient();
		$eAccessToken = $this->createToken($eClient);
		$jwt = $this->sign($eAccessToken);

		$this->assertSigned($eAccessToken, $jwt, 'application active', status: 200, quota: 1, log: 1, address: 0);

		// Hors `ClientLib::disable()`, qui révoquerait le jeton
		\api\Client::model()->whereId($eClient)->update(['status' => \api\Client::DISABLED]);

		$this->assertSigned($eAccessToken, $jwt, 'application désactivée', status: 401, quota: 0, log: 1, address: 1);

	}

	public function testASignedDeadTokenUsesNoQuota(): void {

		$eAccessTokenRevoked = $this->createKey();
		$jwtRevoked = $this->sign($eAccessTokenRevoked);
		\api\AccessTokenLib::revokeByUserAndReference($eAccessTokenRevoked['user'], $eAccessTokenRevoked['reference']);

		$this->assertSigned($eAccessTokenRevoked, $jwtRevoked, 'clé révoquée', status: 401, quota: 0, log: 1, address: 1);

		$eAccessTokenExpired = $this->createKey('-1 hour');

		$this->assertSigned($eAccessTokenExpired, $this->sign($eAccessTokenExpired), 'clé expirée', status: 401, quota: 0, log: 1, address: 1);

		$eClient = $this->createClient();
		$eAccessTokenWithdrawn = $this->createToken($eClient);
		$jwtWithdrawn = $this->sign($eAccessTokenWithdrawn);
		\api\ClientLib::disable($eClient);

		$this->assertSigned($eAccessTokenWithdrawn, $jwtWithdrawn, 'application retirée', status: 401, quota: 0, log: 1, address: 1);

		$eAccessTokenOfficial = $this->createToken($this->createClient(isOfficial: TRUE));
		$jwtOfficial = $this->sign($eAccessTokenOfficial);
		\api\AccessTokenLib::revokeOfficialByUsers([$eAccessTokenOfficial['user']]);

		$this->assertSigned($eAccessTokenOfficial, $jwtOfficial, 'jeton officiel révoqué', status: 401, quota: 0, log: 1, address: 1);

	}

	/** Sans `$devAccessToken`, la clé d'un refus qui précède la route se retrouve par la signature du jeton. */
	public function testASignedDeadKeyIsRecognizedOnAnUnknownRoute(): void {

		$eAccessToken = $this->createKey();
		$jwt = $this->sign($eAccessToken);
		\api\AccessTokenLib::revoke($eAccessToken);

		$this->assertSigned($eAccessToken, $jwt, 'clé révoquée, route inconnue', status: 404, quota: 0, log: 1, address: 1, route: 'devRouteThatDoesNotExist');

	}

	/** Au-delà de son quota, une clé valable garde le code de son refus, et le journal ne grossit plus. */
	public function testALiveKeyOverItsQuotaLeavesNoLine(): void {

		$eAccessToken = $this->createKey();

		\api\RateLimitLib::create(new \api\RateLimit([
			'reference' => $this->eStructure['id'],
			'timestamp' => strtotime(self::DAY.' 08:00:00'),
			'calls' => \api\ApiSetting::RATE_LIMIT_DAY
		]));

		foreach(self::REFUSALS as $name => $call) {
			$this->assertLeft($eAccessToken, 'quota atteint, '.$name, $call, status: $call[2], quota: 0, log: 0, address: 0);
		}

	}

	/** Les jetons officiels morts se comptent par personne : ceux d'une autre ne lui prennent aucune ligne. */
	public function testTheLogOfADeadOfficialTokenCountsByPerson(): void {

		$eAccessToken = $this->createToken($this->createClient(isOfficial: TRUE), '-1 hour');
		$eAccessTokenOther = $this->getDevOfficialAccessToken(new \user\User(['id' => $eAccessToken['user']['id'] + 1]));

		for($i = 0; $i < 500; $i++) {
			\api\RateLimitLib::acceptLogDead($eAccessTokenOther);
		}

		$this->assertLeft($eAccessToken, 'une autre personne au plafond', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 1, address: 1);

	}

	public function testAKeyIsDeadFromItsExpiry(): void {

		$getKey = fn(string $expiry) => new \api\AccessToken([
			'client' => new \api\Client(['status' => \api\Client::ACTIVE, 'isDynamic' => FALSE]),
			'revoked' => FALSE,
			'expiryDateTime' => self::DAY.' '.$expiry
		]);

		$this->assertTrue($getKey('18:00:01')->acceptApi(), 'une seconde avant');
		$this->assertFalse($getKey('18:00:00')->acceptApi(), 'à l\'heure dite');

	}

	/** Le jeton qu'un poste ou le décor d'un test pose à la place d'OAuth, qui ne dit que sa structure, vaut une clé valable. */
	public function testTheDevTokenIsLive(): void {

		\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($this->eStructure['id']);

		$this->assertTrue(\api\ApiSetting::getDevAccessToken()->acceptApi());

	}

	/**
	 * Les clés d'une structure partagent ce nombre, quelle que soit leur personne. Le refus reste le même quand le journal
	 * ne le garde plus.
	 */
	public function testTheLogOfADeadKeyStopsAfterTheDailyNumber(): void {

		$eAccessToken = $this->createKey('-1 hour');
		$eAccessTokenOther = $this->getDevAccessToken($this->eStructure['id'])->merge(['user' => new \user\User(['id' => $eAccessToken['user']['id'] + 1])]);

		for($i = 0; $i < 499; $i++) {
			\api\RateLimitLib::acceptLogDead($eAccessTokenOther);
		}

		$ttl = \Cache::redis()->getClient()->ttl('throttle-api-dead-log-reference-'.$this->eStructure['id'].'-'.self::DAY);

		$this->assertTrue($ttl >= strtotime('tomorrow', \Clock::timestamp()) - \Clock::timestamp(), 'le compte tient jusqu\'à minuit, '.$ttl.' s');

		$this->assertLeft($eAccessToken, 'le cinq centième refus du jour', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 1, address: 1);
		$this->assertLeft($eAccessToken, 'le suivant', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 0, address: 1);

		$this->setClock('2026-06-16 18:00:00');

		$this->assertLeft($eAccessToken, 'le lendemain', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 1, address: 1);

	}

	/** La structure voit les refus de ses clés valables même quand une clé morte insiste, et l'inverse. */
	public function testDeadRefusalsAndQuotaRefusalsAreCountedApart(): void {

		$eAccessTokenLive = $this->createKey();
		$eAccessTokenDead = $this->createKey('-1 hour');

		\api\RateLimitLib::create(new \api\RateLimit([
			'reference' => $this->eStructure['id'],
			'timestamp' => strtotime(self::DAY.' 08:00:00'),
			'calls' => \api\ApiSetting::RATE_LIMIT_DAY
		]));

		for($i = 0; $i < 500; $i++) {
			\api\RateLimitLib::acceptLogDead($eAccessTokenDead);
		}

		$this->assertLeft($eAccessTokenLive, 'clé valable, quota atteint', self::SERVED, status: 429, quota: 0, log: 1, address: 0);

		\user\ThrottleLib::clear('api-dead-log', 'reference-'.$this->eStructure['id'].'-'.self::DAY);

		for($i = 0; $i < 499; $i++) {
			\api\RateLimitLib::acceptLog($eAccessTokenLive);
		}

		$this->assertLeft($eAccessTokenLive, 'le cinq cent unième refus de quota', self::SERVED, status: 429, quota: 0, log: 0, address: 0);
		$this->assertLeft($eAccessTokenDead, 'clé expirée, quota atteint', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 1, address: 1);

	}

	/** L'adresse qui répète ces refus est freinée sur toutes les routes, et une clé valable sert encore depuis une autre. */
	public function testTheAddressOfADeadKeyIsBraked(): void {

		$eAccessTokenLive = $this->createKey();
		$eAccessTokenDead = $this->createKey('-1 hour');

		\user\ThrottleLib::increment('api-ip', self::IP, \user\ThrottleLib::WINDOW_API, \user\ThrottleLib::LIMIT_API_IP - 1);

		$this->assertLeft($eAccessTokenDead, 'le centième refus', self::REFUSALS['route inconnue'], status: 404, quota: 0, log: 1, address: 1);

		foreach(self::REFUSALS + ['route connue' => self::SERVED] as $name => $call) {
			$this->assertLeft($eAccessTokenDead, 'au seuil, '.$name, $call, status: 429, quota: 0, log: 0, address: 0);
		}

		$_SERVER['REMOTE_ADDR'] = self::IP_OTHER;

		$this->assertLeft($eAccessTokenLive, 'une autre adresse', self::SERVED, status: 200, quota: 1, log: 1, address: 0);

	}

	private function assertRefusals(\api\AccessToken $eAccessToken, string $label, int $quota, int $address): void {

		foreach(self::REFUSALS as $name => $call) {
			$this->assertLeft($eAccessToken, $label.', '.$name, $call, status: $call[2], quota: $quota, log: 1, address: $address);
		}

	}

	/**
	 * Le statut d'un appel, les appels qu'il compte sur le quota du jeton, les lignes qu'il laisse au journal et les refus
	 * qu'il compte sur son adresse.
	 */
	private function assertLeft(\api\AccessToken $eAccessToken, string $label, array $call, int $status, int $quota, int $log, int $address): void {
		$this->assertEquals(['status' => $status, 'quota' => $quota, 'log' => $log, 'address' => $address], $this->play($eAccessToken, NULL, $call[0], $call[1]), $label);
	}

	private function assertSigned(\api\AccessToken $eAccessToken, string $jwt, string $label, int $status, int $quota, int $log, int $address, string $route = self::ROUTE): void {
		$this->assertEquals(['status' => $status, 'quota' => $quota, 'log' => $log, 'address' => $address], $this->play($eAccessToken, $jwt, self::VERSION, $route), $label);
	}

	private function createKey(string $expiry = '+1 year'): \api\AccessToken {
		return $this->createToken(\api\ClientLib::getPersonalClient(), $expiry);
	}

	/**
	 * Un appel, et ce qu'il laisse. `$jwt` est le jeton signé que porte l'appel, NULL pour un refus qui précède la route.
	 *
	 * @return array{status: int, quota: int, log: int, address: int} Le statut rendu, les appels comptés sur le quota du jeton,
	 * les lignes gardées au journal et les refus comptés sur l'adresse
	 */
	private function play(\api\AccessToken $eAccessToken, ?string $jwt, string $version, string $route): array {

		if($jwt === NULL) {
			unset($_SERVER['HTTP_AUTHORIZATION']);
			\api\ApiSetting::$devAccessToken = fn() => \api\AccessTokenLib::getByTokenId($eAccessToken['tokenId']);
		} else {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$jwt;
			\api\ApiSetting::$devAccessToken = NULL;
		}

		$quota = $this->countCalls($eAccessToken);
		$log = $this->countLogs($eAccessToken);
		$address = \user\ThrottleLib::count('api-ip', getIp());

		$status = $this->callApi('GET', $route, version: $version)['status'];

		return [
			'status' => $status,
			'quota' => $this->countCalls($eAccessToken) - $quota,
			'log' => $this->countLogs($eAccessToken) - $log,
			'address' => \user\ThrottleLib::count('api-ip', getIp()) - $address,
		];

	}

	private function countCalls(\api\AccessToken $eAccessToken): int {

		$calls = new \Sql('IFNULL(SUM(calls), 0)', 'int');

		return $eAccessToken->isOfficial() ?
			\api\RateLimitUser::model()->whereUser($eAccessToken['user'])->getValue($calls) :
			\api\RateLimit::model()->whereReference($eAccessToken['reference'])->getValue($calls);

	}

	private function countLogs(\api\AccessToken $eAccessToken): int {
		return \api\Log::model()->whereToken($eAccessToken)->count();
	}

	private function createToken(\api\Client $eClient, string $expiry = '+1 year'): \api\AccessToken {

		$eAccessToken = new \api\AccessToken([
			'tokenId' => bin2hex(random_bytes(64)),
			'client' => $eClient,
			'user' => $this->getUser(),
			'reference' => $eClient['isOfficial'] ? NULL : $this->eStructure['id'],
			'name' => 'zzTest clé',
			'scopes' => ['production:read'],
			'expiryDateTime' => date('Y-m-d H:i:s', \Clock::shift($expiry)),
			'revoked' => FALSE,
		]);

		\api\AccessToken::model()->insert($eAccessToken);

		return $eAccessToken;

	}

	/** Hors build() : aucun formulaire ne poste ces valeurs, et le client officiel n'en a pas. */
	private function createClient(bool $isOfficial = FALSE, bool $isDynamic = FALSE, string $status = \api\Client::ACTIVE): \api\Client {

		$eClient = new \api\Client([
			'clientId' => 'zzTest-dead-token-'.bin2hex(random_bytes(8)),
			'name' => 'zzTest application',
			'secret' => NULL,
			'redirectUris' => ['https://example.org/callback'],
			'isConfidential' => FALSE,
			'isPersonal' => FALSE,
			'isOfficial' => $isOfficial,
			'isDynamic' => $isDynamic,
			'status' => $status,
		]);

		\api\Client::model()->insert($eClient);

		return $eClient;

	}

	private function getUser(): \user\User {
		return (\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id']);
	}

	/** Un jeton signé se juge à l'heure de la machine, quand sa ligne expire à celle du test. */
	private function sign(\api\AccessToken $eAccessToken): string {
		return self::signAccessToken($eAccessToken, \Clock::machine() + strtotime($eAccessToken['expiryDateTime']) - \Clock::timestamp());
	}

	/** Le registre des routes est statique, et les fichiers de test suivants le liraient. */
	private function setProbeRoute(bool $exists): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');
		$routes = $property->getValue();

		unset($routes['GET'][self::ROUTE]);

		if($exists) {

			$routes['GET'][self::ROUTE] = [
				'requestMethod' => 'GET',
				'requestRoute' => self::ROUTE,
				'class' => ApiDeadTokenProbe::class,
				'id' => FALSE,
				'callback' => fn(\ApiData $data) => $data->push('probe', TRUE),
				'arguments' => [],
				'scope' => 'production:read',
				'reference' => TRUE
			];

		}

		$property->setValue(NULL, $routes);

	}

}

/**
 * La ressource de la sonde : `\ApiData` en a besoin pour instancier la classe de la route.
 */
class ApiDeadTokenProbe extends \Api {

	public string $scopeName = 'production';

}
?>

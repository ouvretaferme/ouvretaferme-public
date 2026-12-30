<?php
namespace dev;

/**
 * Le corps d'une écriture se juge avant que l'élément se lise : le nombre de valeurs de chaque liste, celui de tout
 * l'envoi, et sa profondeur. Relevé le 2026-12-24, sans borne : 30 Mo de `[1]` demandaient 1,7 Go au seul décodage.
 *
 * Les cas passent par le matériel, dont le corps est court ; une sonde de la même ressource retouche le corps dans son
 * `load()`, comme le font les tâches ou les blocs d'une leçon. Les cas de quota mettent
 * `\api\ApiSetting::$rateLimitActive` à la valeur de la production.
 *
 * Lancement : dev/test package=dev file=ApiBodyLimit
 */
class ApiBodyLimitTest extends ApiTest {

	const PROBE = 'apiBodyLimitProbeAi/{id}';

	const ID_UNKNOWN = 999999999;

	private ?\Closure $dayLimitResolverInitial;
	private \Closure $devAccessTokenInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \work\ToolModel();
	}

	public function setUp(): void {

		$this->dayLimitResolverInitial = new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->getValue();
		$this->devAccessTokenInitial = \api\ApiSetting::$devAccessToken;

		parent::setUp();

		\api\ApiSetting::setDayLimitResolver(fn(int $reference): int => \api\ApiSetting::RATE_LIMIT_DAY);

		// La sonde pose sa route à sa construction, comme une ressource du produit
		ApiBodyLimitProbeApi::$bodies = [];
		new ApiBodyLimitProbeApi();

	}

	public function tearDown(): void {

		new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->setValue(NULL, $this->dayLimitResolverInitial);

		\api\ApiSetting::$devAccessToken = $this->devAccessTokenInitial;
		\api\ApiSetting::$devScopes = NULL;
		\api\ApiSetting::$rateLimitActive = FALSE;

		$property = new \ReflectionProperty(\Api::class, 'routes');

		$routes = $property->getValue();

		unset($routes['PUT'][self::PROBE]);

		$property->setValue(NULL, $routes);

		parent::tearDown();

	}

	/** Le client qui remplit une liste jusqu'à la borne est servi, et une valeur de plus ne laisse rien d'écrit. */
	public function testAListIsWrittenUpToTheLimit(): void {

		$id = $this->createTool();

		$response = $this->putTool($id, ['properties' => array_fill(0, 2000, 'name'), 'name' => 'Deux mille']);

		$this->assertEquals([200, 'Deux mille'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		$response = $this->putTool($id, ['properties' => array_fill(0, 2001, 'name'), 'name' => 'Pas écrit']);

		$this->assertRefusal($response, 'list_too_long', 'La liste properties accepte au plus 2000 valeurs, et cet envoi en contient 2001', ['property' => 'properties', 'max' => 2000, 'total' => 2001]);
		$this->assertEquals('Deux mille', $this->getName($id), 'rien d\'écrit');

	}

	/** Une liste se nomme par son chemin, où qu'elle soit, et un objet se compte comme une liste. */
	public function testEveryLevelIsLimited(): void {

		$id = $this->createTool();

		foreach([
			'cultivations[1].varieties' => ['cultivations' => [['varieties' => [1]], ['varieties' => array_fill(0, 2001, 1)]]],
			'name[0]' => ['name' => [array_fill(0, 2001, 1)]],
			'name.first.second' => ['name' => ['first' => ['second' => array_fill(0, 2001, NULL)]]],
			'expected' => ['properties' => ['name'], 'name' => 'Pas écrit', 'expected' => $this->getObject(2001)],
		] as $property => $body) {

			$response = $this->putTool($id, $body);

			$this->assertEquals([400, 'list_too_long', ['property' => $property, 'max' => 2000, 'total' => 2001]], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['data'] ?? NULL], $property);

		}

		$response = $this->putTool($id, ['properties' => ['name'], 'name' => 'Pas écrit', 'expected' => $this->getObject(2000)]);

		$this->assertEquals([400, 'expected_unknown_property'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un objet à la borne arrive jusqu\'à la ressource');

	}

	/** Le nom d'une liste est écrit par le client, et rien ne borne sa longueur. */
	public function testTheNameOfTheListIsExcerpted(): void {

		$response = $this->putTool($this->createTool(), [str_repeat('é', 1000) => [array_fill(0, 2001, 1)]]);

		$this->assertEquals([400, 'list_too_long', str_repeat('é', 99).'…'], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['data']['property'] ?? NULL]);

	}

	/**
	 * Les valeurs se comptent sur le texte reçu : un JSON coupé, que le décodeur refuserait, se refuse déjà pour sa
	 * longueur, et son propre refus lui revient à la borne.
	 */
	public function testValuesAreCountedBeforeDecoding(): void {

		$id = $this->createTool();

		// Une accolade ouvre déjà le corps ; des crochets sans fin passent la profondeur avant la fin du texte
		foreach([
			',' => ['syntax_error', NULL],
			'[' => ['body_too_deep', ['max' => 7]],
			'{' => ['syntax_error', NULL],
		] as $character => $refusal) {

			$response = $this->putTool($id, '{"name":'.str_repeat($character, 49999));

			$this->assertEquals([400, ...$refusal], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['data'] ?? NULL], $character.' : 50 000 à la borne');

			$response = $this->putTool($id, '{"name":'.str_repeat($character, 50000));

			$this->assertRefusal($response, 'body_too_long', 'Cet envoi contient plus de 50000 valeurs, répartissez-les en plusieurs envois', ['max' => 50000]);

		}

	}

	/**
	 * Deux corps d'un mégaoctet qui en demandaient chacun plus de cinquante au décodage : une longue liste de listes, et
	 * mille piles de cinq cents listes, que les virgules seules ne comptent pas.
	 */
	public function testAHeavyBodyIsNotDecoded(): void {

		$id = $this->createTool();

		foreach([
			'liste de listes' => array_fill(0, 250000, '[1]'),
			'piles de listes' => array_fill(0, 1000, str_repeat('[', 500).str_repeat(']', 500)),
		] as $label => $values) {

			$body = '{"name":['.implode(',', $values).']}';

			unset($values);

			memory_reset_peak_usage();
			$before = memory_get_usage();

			$response = $this->putTool($id, $body);

			$used = round((memory_get_peak_usage() - $before) / 1000000);

			$this->assertEquals([400, 'body_too_long', ['max' => 50000]], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['data'] ?? NULL], $label);
			$this->assertTrue($used < 20, $label.' : '.$used.' Mo pour un corps de '.round(strlen($body) / 1000000).' Mo');

		}

	}

	/**
	 * Le corps le plus profond du produit, un bloc d'écritures relu dans `expected`, a sept niveaux avec le corps
	 * lui-même : il arrive jusqu'à la ressource, qui ne connait pas ce champ du matériel.
	 */
	public function testDepth(): void {

		$id = $this->createTool();

		$getBody = fn(array|string $account) => [
			'properties' => ['name'],
			'name' => 'Pas écrit',
			'expected' => ['settings' => ['entries' => [['date' => '2026-03-12', 'lines' => [['account' => $account]]]]]]
		];

		$response = $this->putTool($id, $getBody('606'));

		$this->assertEquals([400, 'expected_unknown_property', ['property' => 'settings']], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['data'] ?? NULL], 'sept niveaux');

		$response = $this->putTool($id, $getBody(['606']));

		$this->assertRefusal($response, 'body_too_deep', 'Cet envoi contient plus de 7 niveaux de listes et d\'objets imbriqués', ['max' => 7]);

	}

	/** Un fichier voyage en base64 dans le corps : ses mégaoctets sont une seule valeur, que la route du fichier juge. */
	public function testAFileOfSeveralMegabytesIsAccepted(): void {

		$response = $this->callApi('PUT', 'tool/{id}/vignette', ['content' => base64_encode('%PDF-1.4'.random_bytes(6000000))], ['id' => $this->createTool()]);

		$this->assertEquals([400, 'media_invalid_format'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'jugé par la route : ce n\'est pas une image');

	}

	/** Un corps refusé ne fait lire aucun élément, et ne dit donc pas si son identifiant existe. */
	public function testABodyIsRefusedBeforeTheElementIsRead(): void {

		foreach([
			'syntax_error' => '{',
			'body_not_object' => '[1]',
			'body_too_deep' => '{"name":'.str_repeat('[', 8).str_repeat(']', 8).'}',
			'body_too_long' => '{"name":['.str_repeat('1,', 50000).'1]}',
			'list_too_long' => json_encode(['name' => array_fill(0, 2001, 1)]),
		] as $code => $body) {

			$response = $this->putTool(self::ID_UNKNOWN, $body);

			$this->assertEquals([400, $code], [$response['status'], $response['body'][0]['code'] ?? NULL], $code);

		}

		$response = $this->putTool(self::ID_UNKNOWN, ['properties' => ['name'], 'name' => 'Pas écrit']);

		$this->assertEquals([404, 'not_found'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le corps accepté, l\'élément manque');

	}

	/**
	 * Le `load()` d'une ressource se rejoue sous verrou : il repart du corps envoyé et non de sa première retouche, sans
	 * le décoder une seconde fois.
	 */
	public function testARetouchedBodyIsReadAgainAsSent(): void {

		$id = $this->createTool();
		$body = ['properties' => ['name'], 'name' => 'Nom', 'expected' => ['name' => 'Corps API']];

		$response = $this->callApi('PUT', self::PROBE, $body, ['id' => $id]);

		$this->assertEquals([200, 'Nom retouché'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));
		$this->assertEquals([$body, $body], ApiBodyLimitProbeApi::$bodies, 'les deux lectures ont reçu le corps envoyé');

	}

	/** Un jeton, une personne, un accès ou un quota refusés le restent, quel que soit le corps. */
	public function testAuthorizationIsJudgedBeforeTheBody(): void {

		$id = $this->createTool();
		$body = ['name' => array_fill(0, 2001, 1)];

		$eAccessToken = $this->getDevAccessToken($this->eStructure['id']);

		\api\ApiSetting::$devAccessToken = fn() => throw new \AuthentificationApiException('Invalid token', 'invalid_token', 401, []);

		$this->assertEquals([401, 'invalid_token'], $this->getPutRefusal($id, $body), 'jeton');

		\api\ApiSetting::$devAccessToken = fn() => (clone $eAccessToken)->merge(['user' => new \user\User(['id' => self::ID_UNKNOWN])]);

		$this->assertEquals([403, 'user_not_allowed'], $this->getPutRefusal($id, $body), 'personne qui n\'administre pas la structure');

		\api\ApiSetting::$devAccessToken = $this->devAccessTokenInitial;
		\api\ApiSetting::$devScopes = ['production:read'];

		$this->assertEquals([403, 'scope_not_allowed'], $this->getPutRefusal($id, $body), 'accès en lecture');

		\api\ApiSetting::$devScopes = NULL;

		$this->setClock('2026-06-15 18:00:00');

		\api\ApiSetting::$rateLimitActive = TRUE;

		\api\RateLimitLib::create(new \api\RateLimit([
			'reference' => $this->eStructure['id'],
			'timestamp' => strtotime('2026-06-15 08:00:00'),
			'calls' => \api\ApiSetting::RATE_LIMIT_DAY
		]));

		$this->assertEquals([429, 'rate_limit_day'], $this->getPutRefusal($id, $body), 'quota');

		\api\ApiSetting::$rateLimitActive = FALSE;

		$this->assertEquals([400, 'list_too_long'], $this->getPutRefusal($id, $body), 'les mêmes, admis');

	}

	/** Un client en boucle sur un envoi trop long use son quota, et chaque refus a sa ligne au journal. */
	public function testARefusedBodyCountsAsACall(): void {

		$id = $this->createTool();

		$this->setClock('2026-06-15 18:00:00');

		\api\ApiSetting::$rateLimitActive = TRUE;

		$this->putTool($id, ['name' => array_fill(0, 2001, 1)]);
		$this->putTool($id, str_repeat('[', 50001));

		$this->assertEquals(2, \api\RateLimitLib::getLimitsReached($this->eStructure['id'])['day']);

		$cLog = \api\Log::model()
			->select(['id', 'status', 'responseStatusCode', 'responseBody'])
			->whereReference($this->eStructure['id'])
			->whereRoute('tool/{id}')
			->sort(['id' => SORT_DESC])
			->getCollection(0, 2);

		$this->assertEquals(
			[[\api\Log::ERROR, 400, 'body_too_long'], [\api\Log::ERROR, 400, 'list_too_long']],
			$cLog->makeArray(fn(\api\Log $eLog) => [$eLog['status'], $eLog['responseStatusCode'], $eLog['responseBody'][0]['code'] ?? NULL])
		);

	}

	/** Un agent écrit par `writeRoute()`, sans requête : son corps a les mêmes bornes. */
	public function testAnAgentReceivesTheSameRefusal(): void {

		$id = $this->createTool();

		foreach([
			['name' => array_fill(0, 2001, 1)],
			['name' => array_fill(0, 26, array_fill(0, 2000, 1))]
		] as $body) {

			$errors = NULL;

			try {
				\ApiRoute::writeRoute(self::VERSION, 'PUT', 'tool/{id}', $id, json_encode($body), \api\ApiSetting::getDevAccessToken(), \api\ApiSetting::PERSONAL_SCOPE_NAMES);
			} catch(\ApiException $e) {
				$errors = \ApiRoute::getErrors($e);
			}

			$this->assertEquals($this->putTool($id, $body)['body'], $errors);
			$this->assertTrue(in_array($errors[0]['code'] ?? NULL, ['list_too_long', 'body_too_long'], TRUE), json_encode($errors));

		}

	}

	/** Un client HTTP joint parfois un corps à une lecture ou à une suppression, qui n'en attendent pas. */
	public function testReadAndDeleteIgnoreTheBody(): void {

		$id = $this->createTool();

		ApiTestInput::set('{');

		try {
			$read = $this->callApi('GET', 'tool/{id}', get: ['id' => $id]);
			$delete = $this->callApi('DELETE', 'tool/{id}', get: ['id' => $id]);
		} finally {
			ApiTestInput::restore();
		}

		$this->assertEquals([200, 'Corps API'], [$read['status'], $read['body']['name'] ?? NULL], 'lecture');
		$this->assertTrue($delete['status'] < 300, 'suppression : '.json_encode($delete));
		$this->assertEquals(404, $this->callApi('GET', 'tool/{id}', get: ['id' => $id])['status'], 'le matériel est supprimé');

	}

	private function createTool(): int {

		$response = $this->callApi('POST', 'tool', ['name' => 'Corps API', 'action' => NULL, 'stock' => NULL, 'comment' => NULL, 'routineName' => NULL, 'routineValue' => NULL]);

		if($response['status'] !== 201) {
			throw new \Exception('matériel refusé : '.json_encode($response['body']));
		}

		return $response['body']['id'];

	}

	private function putTool(int $id, array|string $body): array {
		return $this->callApi('PUT', 'tool/{id}', $body, ['id' => $id]);
	}

	private function getName(int $id): string {
		return \work\Tool::model()->whereId($id)->getValue('name');
	}

	/**
	 * @return array{0: int, 1: ?string} Le statut et le code
	 */
	private function getPutRefusal(int $id, array $body): array {

		$response = $this->putTool($id, $body);

		return [$response['status'], $response['body'][0]['code'] ?? NULL];

	}

	private function getObject(int $number): array {
		return array_fill_keys(array_map(fn(int $i): string => 'key'.$i, range(1, $number)), NULL);
	}

	private function assertRefusal(array $response, string $code, string $message, array $data): void {

		$this->assertEquals([400, [[
			'type' => 'api_error',
			'code' => $code,
			'message' => $message,
			'data' => $data
		]]], [$response['status'], $response['body']]);

	}

}

/** Le matériel, dont le `load()` complète le nom reçu et rend illisible un second décodage du corps. */
class ApiBodyLimitProbeApi extends \work\Tool_0_1betaApi {

	/** Le corps tel que chaque `load()` l'a reçu */
	public static array $bodies = [];

	public function __construct() {
		$this->update(ApiBodyLimitTest::PROBE);
	}

	public function load(\ApiData $data, array $routeInfo): void {

		parent::load($data, $routeInfo);

		self::$bodies[] = $data->body;

		$data->body['name'] .= ' retouché';
		unset($data->body['expected']);

		$data->requestBody = '{';

	}

}
?>

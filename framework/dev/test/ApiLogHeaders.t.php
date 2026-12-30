<?php
namespace dev;

/**
 * Le journal garde quatorze jours la ligne d'un appel, en-têtes compris, et l'admin du site les montre. Le client et
 * les relais y mettent ce qu'ils veulent, la clé d'un autre service, un nom, une adresse e-mail ou une adresse IP : la
 * ligne ne garde que les cinq en-têtes de \api\LogLib::HEADERS, coupés.
 *
 * Une clé passée dans l'adresse au lieu de l'en-tête y est masquée.
 *
 * Les en-têtes voyagent par $_SERVER, dont GetAllHeadersPolyfill tire getallheaders() en ligne de commande.
 *
 * Lancement : dev/test package=dev file=ApiLogHeaders
 */
class ApiLogHeadersTest extends ApiTest {

	const ROUTE = 'system';

	/** Des valeurs inventées, chacune reconnaissable dans la ligne si elle y entrait. */
	const REFUSED = [
		'Apikey' => 'cle-inventee-4f1c',
		'Proxy-Authorization' => 'Basic jeton-invente-77ab',
		'Authorization' => 'Bearer jeton-invente-90de',
		'Cookie' => 'session=cookie-invente-31fe',
		'User-Email' => 'camille.invente@exemple.test',
		'X-Forwarded-For' => '203.0.113.45',
		'X-Sonde-Inconnue' => 'valeur-inconnue-58ca',
	];

	private array $serverInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \api\LogModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->serverInitial = $_SERVER;

		// Un en-tête posé par un fichier précédent du paquet se lirait dans les lignes de celui-ci
		$_SERVER = array_filter($_SERVER, fn(string $name) => str_starts_with($name, 'HTTP_') === FALSE, ARRAY_FILTER_USE_KEY);
		unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);

	}

	public function tearDown(): void {

		$_SERVER = $this->serverInitial;

		parent::tearDown();

	}

	public function testOnlyNamedHeadersAreLogged(): void {

		$kept = $this->getKept();

		$this->assertEquals(array_keys($kept), \api\LogLib::HEADERS, 'un en-tête de plus dans la liste se décide ici aussi');

		foreach($kept + self::REFUSED as $name => $value) {
			$this->setHeader($name, $value);
		}

		$headers = $this->callLogged();

		ksort($kept);

		$this->assertEquals($kept, $headers, 'les cinq en-têtes gardés, et eux seuls');
		$this->assertNoneRefused($headers, 'appel');

	}

	/**
	 * nginx et php-fpm rendent tous les noms sous une même casse, qu'un autre serveur laisse comme le client l'a
	 * écrite.
	 */
	public function testNamesIgnoreCase(): void {

		$kept = $this->getKept();

		$cases = [
			'minuscules' => strtolower(...),
			'majuscules' => strtoupper(...),
			'mêlées' => lcfirst(...),
		];

		foreach($cases as $case => $write) {

			$sent = [];

			foreach($kept + self::REFUSED as $name => $value) {
				$sent[$write($name)] = $value;
			}

			$headers = new \ReflectionMethod(\api\LogLib::class, 'getHeadersLogged')->invoke(NULL, $sent);

			$this->assertEquals(array_values($kept), array_values($headers), $case.' : les cinq en-têtes gardés');
			$this->assertNoneRefused($headers, $case);

		}

	}

	/** Les accents, de deux octets chacun, sont décalés d'un octet : une coupe à l'octet tombe au milieu d'un caractère. */
	public function testLongHeaderIsCut(): void {

		$this->setHeader('User-Agent', 'a'.str_repeat('é', 5000));

		$this->assertEquals('a'.str_repeat('é', 254), $this->callLogged()['User-Agent'] ?? NULL, '255 caractères sur 5 001');

		$this->setHeader('User-Agent', 'a'.str_repeat('é', 254));

		$this->assertEquals('a'.str_repeat('é', 254), $this->callLogged()['User-Agent'] ?? NULL, '255 caractères, en entier');

	}

	/** Un octet hors UTF-8 écarte son en-tête, et l'appel aboutit. */
	public function testInvalidEncodingIsNotLogged(): void {

		$this->setHeader('User-Agent', "Sonde \xE9");
		$this->setHeader('Content-Type', 'application/json');

		$this->assertEquals(['Content-Type' => 'application/json'], $this->callLogged());

	}

	/** Un appel accepté sous sa clé peut en répéter une dans son adresse, que sa ligne garderait lisible. */
	public function testKeyInAddressIsHidden(): void {

		$key = bin2hex(random_bytes(20));
		$hidden = ErrorPhpLib::HIDDEN_VALUE;
		$lengthMax = \api\Log::model()->getPropertyRange('requestUrl')[1];
		$pathCut = '/'.str_repeat('a/', intdiv($lengthMax - 20, 2));

		foreach([
			'une clé nommée' => ['/system?access_token=court&limit=2', 'system', '/system?access_token='.$hidden.'&limit=2', 'system'],
			'une clé sous un autre nom' => ['/system?q='.$key, 'system', '/system?q='.$hidden, 'system'],
			'une clé dans le chemin' => ['/system/'.$key, 'system/'.$key, '/system/'.$hidden, 'system/'.$hidden],
			'une clé à cheval sur la coupe' => [$pathCut.'?q='.$key, 'system', mb_substr($pathCut.'?q='.$hidden, 0, $lengthMax), 'system'],
			'une adresse sans clé' => ['/task/12?dateFrom=2026-12-01&ids=1,2', 'task/{id}', '/task/12?dateFrom=2026-12-01&ids=1,2', 'task/{id}'],
		] as $case => [$requestUrl, $route, $requestUrlExpected, $routeExpected]) {

			$eLog = \api\LogLib::createFromRequest($this->getDevAccessToken($this->eStructure['id']), $route, 'get', $requestUrl);

			$eLogStored = \api\Log::model()
				->select(['requestUrl', 'route'])
				->whereId($eLog['id'])
				->get();

			$this->assertEquals([$requestUrlExpected, $routeExpected], [$eLogStored['requestUrl'], $eLogStored['route']], $case);

		}

	}

	private function getKept(): array {

		return [
			'User-Agent' => 'Sonde/1.0 (essai)',
			'Content-Type' => 'application/json',
			// Une valeur nulle se garde comme une autre
			'Content-Length' => '0',
			// Une autre structure que celle de la clé ferait refuser l'appel
			'X-Structure' => (string)$this->eStructure['id'],
			'X-App-Version' => '12',
		];

	}

	private function setHeader(string $name, string $value): void {

		$key = strtoupper(str_replace('-', '_', $name));

		$_SERVER[in_array($name, ['Content-Type', 'Content-Length']) ? $key : 'HTTP_'.$key] = $value;

	}

	/** Les en-têtes que garde la ligne d'un appel qui aboutit. */
	private function callLogged(): array {

		$logLast = (int)\api\Log::model()->getValue(new \Sql('MAX(id)', 'int'));

		$response = $this->callApi('GET', self::ROUTE);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		// La structure et la route bornent la lecture : une autre session appelle l'API au même moment
		$eLog = \api\Log::model()
			->select(['id', 'requestHeaders'])
			->whereId('>', $logLast)
			->whereReference($this->eStructure['id'])
			->whereRoute(self::ROUTE)
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertTrue($eLog->notEmpty(), 'l\'appel a sa ligne au journal');

		$headers = $eLog['requestHeaders'] ?? [];

		// Une colonne JSON range ses clés à sa façon
		ksort($headers);

		return $headers;

	}

	private function assertNoneRefused(array $headers, string $case): void {

		$logged = json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		foreach(self::REFUSED as $name => $value) {
			$this->assertFalse(stripos($logged, $name), $case.' : '.$name.' gardé par son nom');
			$this->assertFalse(stripos($logged, $value), $case.' : '.$name.' gardé par sa valeur');
		}

	}

}
?>

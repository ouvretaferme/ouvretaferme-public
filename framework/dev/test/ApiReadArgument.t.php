<?php
namespace dev;

/**
 * Les arguments d'une lecture par identifiant (`ModuleApi::read()`), qui disent ce qu'elle charge :
 * `ModuleApi::load()` les lit après l'identifiant et avant l'élément, qui n'est lu qu'une fois. Lus après lui,
 * ils arriveraient trop tard, et la lecture seule d'une ressource ne pourrait pas rendre ce que sa liste rend.
 * Une route posée autrement les lit après l'élément.
 *
 * Une sonde sur le pluviomètre note, à chaque lecture de l'élément, la valeur de l'argument à cet instant.
 *
 * Lancement : dev/test package=dev file=ApiReadArgument
 */
class ApiReadArgumentTest extends ApiTest {

	const PROBE = 'apiReadArgumentProbeAi/{id}';

	const PROBE_REQUEST = 'apiReadArgumentProbeAi/{id}/request';

	const UNKNOWN = 999999999;

	protected function getTransactionModel(): \ModuleModel {
		return new \toolbox\GaugeModel();
	}

	public function setUp(): void {

		parent::setUp();

		ApiReadArgumentProbeApi::$read = [];

		new ApiReadArgumentProbeApi();

	}

	/** Le registre des routes est statique : les tests suivants y verraient celles de la sonde. */
	public function tearDown(): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');

		$routes = $property->getValue();

		unset($routes['GET'][self::PROBE], $routes['GET'][self::PROBE_REQUEST]);

		$property->setValue(NULL, $routes);

		parent::tearDown();

	}

	/** Insertion directe : le cas ne lit du pluviomètre que son identifiant. */
	private function createGauge(): int {

		$eGauge = new \toolbox\Gauge([
			'structure' => $this->eStructure,
			'zone' => new \map\Zone(),
			'status' => \toolbox\Gauge::ACTIVE,
		]);

		\toolbox\Gauge::model()->insert($eGauge);

		return $eGauge['id'];

	}

	/** Le statut de la réponse, les codes de son refus et ce que la sonde a noté. */
	private function read(array $get, string $route = self::PROBE): array {

		ApiReadArgumentProbeApi::$read = [];

		$response = $this->callApi('GET', $route, get: $get);

		return [$response['status'], ($response['status'] === 200) ? NULL : array_column($response['body'], 'code'), ApiReadArgumentProbeApi::$read];

	}

	/** L'argument est connu quand l'élément se lit, une seule fois, et la réponse garde ce que le `load()` de la ressource a posé. */
	public function testArgumentIsKnownWhenTheElementIsRead(): void {

		$id = $this->createGauge();

		$this->assertEquals([200, NULL, [TRUE]], $this->read(['id' => $id, 'detailed' => '1']));
		$this->assertEquals([200, NULL, [FALSE]], $this->read(['id' => $id, 'detailed' => '0']));
		$this->assertEquals([200, NULL, [NULL]], $this->read(['id' => $id]), 'absent');
		$this->assertEquals([200, NULL, [FALSE]], $this->read(['id' => $id, 'detailed' => '']), 'vide, comme à 0');

		$response = $this->callApi('GET', self::PROBE, get: ['id' => $id, 'detailed' => '1']);

		$this->assertEquals([$id, \toolbox\Gauge::INACTIVE], [$response['body']['id'], $response['body']['status']], 'l\'élément rendu est celui que la ressource a retouché');

	}

	/** Un argument illisible est refusé une fois, et un identifiant illisible ou inconnu le devance. */
	public function testUnreadableArgumentIsRefusedOnce(): void {

		$id = $this->createGauge();

		$this->assertEquals([400, ['detailed.check'], [NULL]], $this->read(['id' => $id, 'detailed' => 'chien']));
		$this->assertEquals([404, ['not_found'], [NULL]], $this->read(['id' => self::UNKNOWN, 'detailed' => 'chien']), 'un identifiant inconnu');
		$this->assertEquals([404, ['not_found'], [TRUE]], $this->read(['id' => self::UNKNOWN, 'detailed' => '1']), 'un identifiant inconnu, l\'argument lisible');
		$this->assertEquals([400, ['id.check'], []], $this->read(['id' => 'abc', 'detailed' => 'chien']), 'un identifiant illisible');

	}

	/** Une route posée par `requestGet()` lit l'élément avant ses arguments, et les refuse de même. */
	public function testOtherRouteReadsTheElementFirst(): void {

		$id = $this->createGauge();

		$this->assertEquals([200, NULL, [NULL]], $this->read(['id' => $id, 'detailed' => '1'], self::PROBE_REQUEST));
		$this->assertEquals([400, ['detailed.check'], [NULL]], $this->read(['id' => $id, 'detailed' => 'chien'], self::PROBE_REQUEST));

	}

}

/** La ressource du pluviomètre, qui note la valeur de `detailed` à chaque lecture de l'élément et le retouche une fois chargé. */
class ApiReadArgumentProbeApi extends \toolbox\Gauge_0_1betaApi {

	public static array $read = [];

	public function __construct() {

		$arguments = ['?detailed' => new \FilterValidator('bool')];

		$this->read(ApiReadArgumentTest::PROBE, $arguments);

		$this->requestGet(ApiReadArgumentTest::PROBE_REQUEST, $arguments, function(\ApiData $data) {
			$data->pushObject(NULL, $data->e);
		});

	}

	#[\Override]
	public function load(\ApiData $data, array $routeInfo): void {

		parent::load($data, $routeInfo);

		$data->e['status'] = \toolbox\Gauge::INACTIVE;

	}

	#[\Override]
	public function getNewModel(\ApiData $data): \toolbox\GaugeModel {

		self::$read[] = $data->get('?detailed');

		return parent::getNewModel($data);

	}

}
?>

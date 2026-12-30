<?php
namespace dev;

/**
 * Ce qu'un refus rend et ce que le journal en garde, qu'une longue liste et un client en boucle faisaient grossir sans fin.
 *
 * Une réponse donne au plus `\ApiRoute::RESOURCE_ERRORS_LIMIT` refus de données, puis leur total. Relevé le 2026-12-24 :
 * 1 000 articles fautifs, 14 Ko, revenaient en 8 000 refus et 1,3 Mo, que le journal gardait quatorze jours.
 *
 * Un appel refusé pour quota laisse sa ligne au journal jusqu'à `\api\ApiSetting::RATE_LIMIT_LOG_DAY` par jour. Le quota ne
 * compte rien en dev : les cas qui l'éprouvent mettent `\api\ApiSetting::$rateLimitActive` à la valeur de la production, un
 * jour où aucun appel n'est compté.
 *
 * Lancement : dev/test package=dev file=ApiRefusalLimit
 */
class ApiRefusalLimitTest extends ApiTest {

	const ROUTE = 'devRefusalProbe';

	const DAY = '2026-06-15';

	private ?\Closure $dayLimitResolverInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \api\LogModel();
	}

	/** Le plafond du jour que l'application branche lit l'offre de la structure : celui du cadriciel suffit aux cas. */
	public function setUp(): void {

		$this->dayLimitResolverInitial = new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->getValue();

		parent::setUp();

		\api\ApiSetting::setDayLimitResolver(fn(int $reference): int => \api\ApiSetting::RATE_LIMIT_DAY);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\api\ApiSetting::class, 'dayLimitResolver')->setValue(NULL, $this->dayLimitResolverInitial);
		\api\ApiSetting::$rateLimitActive = FALSE;

		$this->setProbeRoute(NULL);

		parent::tearDown();

	}

	public function testEveryErrorIsGivenUpToTheLimit(): void {

		$this->setProbeRoute(100);

		$response = $this->callApi('GET', self::ROUTE);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals($this->getProbeCodes(100), array_column($response['body'], 'code'), 'les cent refus, et rien d\'autre');

	}

	public function testBeyondTheLimitTheLastEntryGivesTheTotal(): void {

		foreach([101, 150] as $total) {

			$this->setProbeRoute($total);

			$response = $this->callApi('GET', self::ROUTE);

			$this->assertEquals(400, $response['status']);
			$this->assertEquals([...$this->getProbeCodes(100), 'errors_truncated'], array_column($response['body'], 'code'), $total.' refus : les cent premiers, puis l\'entrée du total');

			$this->assertEquals([
				'type' => 'api_error',
				'code' => 'errors_truncated',
				'message' => 'Cet envoi contient '.$total.' erreurs, corrigez les 100 premières puis recommencez pour lire les suivantes',
				'data' => ['total' => $total]
			], $response['body'][100], $total.' refus : l\'entrée du total');

		}

	}

	/** Un agent reçoit ses refus par `getErrors()`, sans passer par `run()`, et son appel a sa ligne au journal. */
	public function testAnAgentReadsTheSameList(): void {

		$this->setProbeRoute(150);

		$last = $this->getLastLogId();
		$errors = [];

		try {
			\ApiRoute::readRoute(self::VERSION, self::ROUTE, [], \api\ApiSetting::getDevAccessToken(), ['production:read']);
		} catch(\ApiException $e) {
			$errors = \ApiRoute::getErrors($e);
		}

		$codes = [...$this->getProbeCodes(100), 'errors_truncated'];

		$this->assertEquals($codes, array_column($errors, 'code'));
		$this->assertEquals([$codes], $this->getLogsAfter($last)->makeArray(fn(\api\Log $eLog) => array_column($eLog['responseBody'], 'code')), 'le journal garde la même liste');

	}

	public function testAThousandItemsStayLight(): void {

		$sale = $this->createSale();
		$last = $this->getLastLogId();

		$response = $this->callApi('PATCH', 'sale/{id}/addProducts', ['productsList' => array_fill(0, 1000, ['product' => 0])], ['id' => $sale]);

		$this->assertEquals([400, 101], [$response['status'], count($response['body'])]);
		$this->assertTrue($response['body'][100]['data']['total'] >= 1000, 'chaque article a au moins un refus, '.$response['body'][100]['data']['total'].' en tout');

		$size = strlen(\JsonView::formatArray($response['body']));

		$this->assertTrue($size > 0 and $size < 50000, 'la réponse pèse '.$size.' octets');

		$cLog = $this->getLogsAfter($last);

		$this->assertEquals(1, $cLog->count());

		// Une colonne JSON rend les clés d'un objet dans un ordre à elle
		$getValues = fn(array $errors) => array_map(fn(array $error) => [$error['type'], $error['code'], $error['message'], $error['data'] ?? NULL], $errors);

		$this->assertEquals($getValues($response['body']), $getValues($cLog->first()['responseBody']), 'le journal garde la réponse');

	}

	public function testACallBeyondTheDayIsLogged(): void {

		$this->reachDayLimit();

		$last = $this->getLastLogId();
		$response = $this->callApi('GET', 'system');

		$this->assertEquals([429, 'rate_limit_day'], [$response['status'], $response['body'][0]['code'] ?? NULL]);

		$this->assertEquals(
			[['system', \api\Log::RATE_LIMIT, 429, 'rate_limit_day']],
			$this->getLogsAfter($last)->makeArray(fn(\api\Log $eLog) => [$eLog['route'], $eLog['status'], $eLog['responseStatusCode'], $eLog['responseBody'][0]['code'] ?? NULL]),
			'une ligne, close'
		);

	}

	/** Le refus reste le même quand le journal ne le garde plus. */
	public function testTheLogStopsAfterTheDailyNumber(): void {

		$this->reachDayLimit();
		$this->countRefusals(\api\ApiSetting::getDevAccessToken(), 499);

		$this->assertEquals([429, 1], $this->callRefused(), 'le cinq centième refus du jour a sa ligne');

		$ttl = \Cache::redis()->getClient()->ttl('throttle-api-rate-limit-log-reference-'.$this->eStructure['id'].'-'.self::DAY);

		$this->assertTrue($ttl >= strtotime('tomorrow', \Clock::timestamp()) - \Clock::timestamp(), 'le compte tient jusqu\'à minuit, '.$ttl.' s');

		$this->assertEquals([429, 0], $this->callRefused(), 'le suivant n\'en a pas');

		$this->setClock('2026-06-16 18:00:00');
		$this->seedCalls('2026-06-16 08:00:00');

		$this->assertEquals([429, 1], $this->callRefused(), 'le lendemain, les refus reprennent leur ligne');

	}

	/** Toutes les clés d'une structure partagent son quota, donc aussi le nombre de ses refus gardés, quelle que soit leur personne. */
	public function testKeysOfAStructureShareTheNumber(): void {

		$this->reachDayLimit();

		$getKey = fn(int $id) => $this->getDevAccessToken($this->eStructure['id'])->merge(['id' => $id, 'user' => new \user\User(['id' => $id])]);

		$this->countRefusals($getKey(1), 250);
		$this->countRefusals($getKey(2), 249);

		$this->assertEquals([429, 1], $this->callRefused(), 'le cinq centième refus, clés confondues');
		$this->assertEquals([429, 0], $this->callRefused(), 'le suivant');

	}

	/** Le quota d'une application officielle est celui de sa personne, dont l'identifiant peut être celui d'une structure. */
	public function testAPersonDoesNotUseTheNumberOfAStructure(): void {

		$this->reachDayLimit();
		$this->countRefusals($this->getDevOfficialAccessToken(new \user\User(['id' => $this->eStructure['id']])), 500);

		$this->assertEquals([429, 1], $this->callRefused());

	}

	public function testAnAcceptedCallCountsOnce(): void {

		$this->openRateLimit();

		$last = $this->getLastLogId();

		$this->assertEquals(200, $this->callApi('GET', 'system')['status']);
		$this->assertEquals([[\api\Log::SUCCESS, 200]], $this->getLogsAfter($last)->makeArray(fn(\api\Log $eLog) => [$eLog['status'], $eLog['responseStatusCode']]));
		$this->assertEquals(1, \api\RateLimitLib::getLimitsReached($this->eStructure['id'])['day']);

	}

	/**
	 * Le quota se lit avant que l'appel ait sa ligne : la panne rend l'erreur interne de tout appel, sans ligne, et l'appel
	 * suivant se sert.
	 */
	public function testAFailureDuringTheRateLimitIsAnInternalError(): void {

		$this->openRateLimit();

		$redirected = new \ReflectionProperty(\ModuleModel::class, 'basesRedirected');
		$redirectedInitial = $redirected->getValue();

		// Une base sans la table du quota, que redirectModules() refuserait faute de la connaitre
		$redirected->setValue(NULL, ['api\RateLimit' => 'information_schema']);

		try {
			$this->assertInternalError('la base ne rend pas le quota', 'information_schema');
		} finally {
			$redirected->setValue(NULL, $redirectedInitial);
		}

		$this->assertEquals(200, $this->callApi('GET', 'system')['status'], 'la base revenue');

		$this->seedCalls(self::DAY.' 08:00:00');

		// Le frein par adresse lit Redis avant le quota : seule l'écriture du compte des refus tombe en panne
		$broken = new class extends \RedisCache {

			public function get(string $key) {
				return FALSE;
			}

			public function getClient(...$arguments) {
				throw new \RedisException('Connection refused');
			}

		};

		$instances = new \ReflectionProperty(\Cache::class, 'instances');
		$instancesInitial = $instances->getValue();

		$instances->setValue(NULL, ['redis' => $broken] + $instancesInitial);

		try {
			$this->assertInternalError('Redis ne compte pas le refus', 'Connection refused');
		} finally {
			$instances->setValue(NULL, $instancesInitial);
		}

		$this->assertEquals([429, 1], $this->callRefused(), 'Redis revenu');

	}

	/** L'erreur est remise à la chaine d'erreur, qui l'écrit en ligne de commande et que rien n'enregistre ici. */
	private function assertInternalError(string $label, string $trace): void {

		$last = $this->getLastLogId();

		$saveErrorInitial = ErrorPhpLib::$saveError;
		ErrorPhpLib::saveError(FALSE);

		ob_start();

		try {
			$response = $this->callApi('GET', 'system');
		} finally {
			$output = ob_get_clean();
			ErrorPhpLib::saveError($saveErrorInitial);
		}

		$this->assertEquals([500, [['type' => 'api_error', 'code' => 'internal_error', 'message' => 'Une erreur interne est survenue']]], [$response['status'], $response['body']], $label);
		$this->assertTrue(str_contains($output, $trace), $label.' : la panne est celle du cas, et sa trace est gardée');
		$this->assertEquals(0, $this->getLogsAfter($last)->count(), $label.' : aucune ligne');
		$this->assertTrue(\ApiRoute::getLog()->empty() and \ApiRoute::getAccessToken()->empty(), $label.' : rien ne reste de l\'appel');

	}

	private function openRateLimit(): void {
		$this->setClock(self::DAY.' 18:00:00');
		\api\ApiSetting::$rateLimitActive = TRUE;
	}

	private function reachDayLimit(): void {
		$this->openRateLimit();
		$this->seedCalls(self::DAY.' 08:00:00');
	}

	private function seedCalls(string $datetime): void {

		\api\RateLimitLib::create(new \api\RateLimit([
			'reference' => $this->eStructure['id'],
			'timestamp' => strtotime($datetime),
			'calls' => \api\ApiSetting::RATE_LIMIT_DAY
		]));

	}

	private function countRefusals(\api\AccessToken $eAccessToken, int $number): void {

		for($i = 0; $i < $number; $i++) {
			\api\RateLimitLib::acceptLog($eAccessToken);
		}

	}

	/**
	 * @return array{0: int, 1: int} Le statut rendu et le nombre de lignes que l'appel laisse
	 */
	private function callRefused(): array {

		$last = $this->getLastLogId();

		return [$this->callApi('GET', 'system')['status'], $this->getLogsAfter($last)->count()];

	}

	private function getLastLogId(): int {
		return (int)\api\Log::model()->getValue(new \Sql('MAX(id)', 'int'));
	}

	private function getLogsAfter(int $id): \Collection {

		return \api\Log::model()
			->select('route', 'status', 'responseStatusCode', 'responseBody')
			->whereReference($this->eStructure['id'])
			->whereId('>', $id)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function createSale(): int {

		$country = $this->eStructure['legalCountry']['id'];

		$customer = $this->callApi('POST', 'customer', [
			'category' => \selling\Customer::PRIVATE,
			'firstName' => 'TEST API', 'lastName' => 'Refus',
			'commercialName' => NULL, 'name' => NULL, 'legalName' => NULL, 'contactName' => NULL,
			'deliveryStreet1' => NULL, 'deliveryStreet2' => NULL, 'deliveryPostcode' => NULL, 'deliveryCity' => NULL, 'deliveryCountry' => $country,
			'invoiceStreet1' => NULL, 'invoiceStreet2' => NULL, 'invoicePostcode' => NULL, 'invoiceCity' => NULL, 'invoiceCountry' => $country,
			'siret' => NULL, 'vatNumber' => NULL, 'vatApplication' => \selling\Customer::NORMAL,
			'electronicAddress' => NULL, 'email' => NULL, 'phone' => NULL,
			'walletEnabled' => FALSE, 'defaultPaymentMethod' => NULL
		]);

		$sale = $this->callApi('POST', 'sale', [
			'customer' => $customer['body']['id'] ?? NULL,
			'deliveredAt' => \Clock::date(),
			'shipping' => NULL,
			'preparationStatus' => \selling\Sale::DRAFT,
			'productsList' => []
		]);

		if($sale['status'] !== 201) {
			throw new \Exception('vente refusée : '.json_encode([$customer['body'], $sale['body']]));
		}

		return $sale['body']['id'];

	}

	/**
	 * @return string[]
	 */
	private function getProbeCodes(int $number): array {
		return array_map(fn(int $i): string => 'Tool::probe'.$i.'.check', range(1, $number));
	}

	/**
	 * Une route qui refuse avec `$number` fails, ou plus de route : aucune du produit n'en rend un nombre choisi. Le registre
	 * est statique, et les fichiers de test suivants le liraient.
	 */
	private function setProbeRoute(?int $number): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');
		$routes = $property->getValue();

		unset($routes['GET'][self::ROUTE]);

		if($number !== NULL) {

			$routes['GET'][self::ROUTE] = [
				'requestMethod' => 'GET',
				'requestRoute' => self::ROUTE,
				'class' => ApiRefusalProbe::class,
				'id' => FALSE,
				'callback' => function(\ApiData $data) use($number) {

					$fw = new \FailWatch();

					foreach($this->getProbeCodes($number) as $code) {
						\Fail::log('work\\'.$code);
					}

					throw new \ResourceApiException($fw);

				},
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
class ApiRefusalProbe extends \Api {

	public string $scopeName = 'production';

}
?>

<?php
namespace dev;

/**
 * Un refus nomme ce que le client a écrit, clé d'un corps ou route, sans le recopier en entier. Rien ne borne une clé
 * JSON : relevé le 2026-12-24, une clé inconnue de 1 Mo revenait en 1 à 2 Mo dans la réponse, et le journal gardait ce
 * refus quatorze jours.
 *
 * Un cas par endroit où le socle recopie un nom reçu. Les noms des entrées de liste se jouent sur les règlements
 * d'une vente (`selling/test/SaleApi`), la valeur refusée sur les prix d'un marché (`selling/test/MarketApi`).
 *
 * Lancement : dev/test package=dev file=ApiErrorExcerpt
 */
class ApiErrorExcerptTest extends ApiTest {

	/** Ce que pèse un refus, en octets : sa phrase, son code, et le nom coupé écrit deux fois. */
	const SIZE_MAX = 1000;

	protected function getTransactionModel(): \ModuleModel {
		return new \work\ToolModel();
	}

	private function getBody(array $override = []): array {
		return $override + ['name' => 'Coupe API', 'action' => NULL, 'stock' => NULL, 'comment' => NULL, 'routineName' => NULL, 'routineValue' => NULL];
	}

	private function createTool(): int {

		$response = $this->callApi('POST', 'tool', $this->getBody());

		if($response['status'] !== 201) {
			throw new \Exception('matériel refusé : '.json_encode($response['body']));
		}

		return $response['body']['id'];

	}

	/**
	 * Trois noms de 1 Mo. Les accents, de deux octets chacun, sont décalés d'un octet dans le troisième : une coupe à
	 * l'octet tombe au milieu d'un caractère dans l'un des deux, et la réponse ne s'encode plus.
	 */
	private function getNames(): array {

		return [
			'sans accent' => str_repeat('a', 1000000),
			'accentué' => str_repeat('é', 500000),
			'accentué, décalé d\'un octet' => 'a'.str_repeat('é', 500000)
		];

	}

	private function assertExcerpt(array $response, int $status, string $code, string $name, string $label): void {

		$error = $response['body'][0] ?? [];

		$this->assertEquals([$status, $code], [$response['status'], $error['code'] ?? NULL], $label);

		$size = strlen(\JsonView::formatArray($response['body']));

		$this->assertTrue($size > 0 and $size < self::SIZE_MAX, $label.' : la réponse pèse '.$size.' octets');
		$this->assertTrue(str_contains($error['message'] ?? '', mb_substr($name, 0, 90)), $label.' : le début du nom se lit, « '.mb_substr($error['message'] ?? '', 0, 200).' »');

	}

	public function testBodyKeyIsExcerpted(): void {

		$id = $this->createTool();

		foreach($this->getNames() as $case => $name) {

			$this->assertExcerpt($this->callApi('POST', 'tool', $this->getBody([$name => 1])), 400, 'property_unknown', $name, 'création, clé '.$case);
			$this->assertExcerpt($this->callApi('PUT', 'tool/{id}', ['properties' => ['name'], 'name' => 'Autre', $name => 1], ['id' => $id]), 400, 'property_unknown', $name, 'modification, clé '.$case);

		}

	}

	public function testPropertiesNameIsExcerpted(): void {

		$id = $this->createTool();

		foreach($this->getNames() as $case => $name) {
			$this->assertExcerpt($this->callApi('PUT', 'tool/{id}', ['properties' => [$name]], ['id' => $id]), 400, 'property_unknown', $name, 'properties, nom '.$case);
		}

	}

	/** Le nom revient deux fois, dans la phrase et dans le détail. */
	public function testExpectedNameIsExcerpted(): void {

		$id = $this->createTool();

		foreach($this->getNames() as $case => $name) {

			$response = $this->callApi('PUT', 'tool/{id}', ['properties' => ['name'], 'name' => 'Autre', 'expected' => [$name => 1]], ['id' => $id]);

			$this->assertExcerpt($response, 400, 'expected_unknown_property', $name, 'expected, nom '.$case);
			$this->assertEquals(mb_substr($name, 0, \ApiException::EXCERPT_LENGTH - 1).'…', $response['body'][0]['data']['property'] ?? NULL, 'expected, nom '.$case.' : le détail porte le nom coupé');

		}

	}

	public function testRouteIsExcerpted(): void {

		foreach($this->getNames() as $case => $name) {
			$this->assertExcerpt($this->callApi('GET', $name), 404, 'unknown_route', $name, 'route '.$case);
		}

	}

	/** La bibliothèque du jeton cite une date illisible en entier, avant de vérifier la signature. */
	public function testTokenDateIsExcerpted(): void {

		$encode = fn(array|string $part): string => rtrim(strtr(base64_encode(is_array($part) ? json_encode($part) : $part), '+/', '-_'), '=');

		$response = $this->callWithToken($encode(['typ' => 'JWT', 'alg' => 'RS256']).'.'.$encode(['exp' => str_repeat('a', 5000)]).'.'.$encode('signature'));

		$error = $response['body'][0] ?? [];

		$this->assertEquals([401, 'access_denied'], [$response['status'], $error['code'] ?? NULL], 'jeton refusé, la paire de clés du serveur posée par api/configure/generateKeys');
		$this->assertTrue(str_contains($error['message'] ?? '', 'Value is not in the allowed date format: aaa'), 'le début de la raison se lit, « '.mb_substr($error['message'] ?? '', 0, 200).' »');

		$size = strlen(\JsonView::formatArray($response['body']));

		$this->assertTrue($size > 0 and $size < self::SIZE_MAX, 'la réponse pèse '.$size.' octets');

	}

	/** Le vrai `getAuthorization()`, que le jeton de dev court-circuite : l'en-tête voyage par $_SERVER, rendu en entier. */
	private function callWithToken(string $token): array {

		$server = $_SERVER;
		$devAccessToken = \api\ApiSetting::$devAccessToken;

		\api\ApiSetting::$devAccessToken = NULL;

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['HTTP_HOST'] = 'dev-ouvretaferme.org';
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;

		try {
			return $this->callApi('GET', 'system');
		} finally {
			$_SERVER = $server;
			\api\ApiSetting::$devAccessToken = $devAccessToken;
		}

	}

	/** Le journal garde le refus tel que le client l'a reçu. */
	public function testLogKeepsTheExcerpt(): void {

		$id = $this->createTool();
		$response = $this->callApi('PUT', 'tool/{id}', ['properties' => [str_repeat('é', 500000)]], ['id' => $id]);

		$eLog = \api\Log::model()
			->select(['responseBody', 'responseStatusCode'])
			->whereReference($this->eStructure['id'])
			->whereRoute('tool/{id}')
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertEquals([400, $response['body'][0]['message']], [$eLog['responseStatusCode'], $eLog['responseBody'][0]['message'] ?? NULL]);
		$this->assertTrue(strlen(json_encode($eLog['responseBody'])) < self::SIZE_MAX, 'le refus gardé pèse '.strlen(json_encode($eLog['responseBody'])).' octets');

	}

	/** Une lettre de trop dans le plus long des noms publiés se lit encore. */
	public function testPublishedNamesAreWhole(): void {

		$names = [];

		foreach(ApiUi::getFields() as $fields) {
			$names = [...$names, ...$this->getPaths(['properties' => $fields])];
		}

		// `body` vaut FALSE sur une route qui n'en attend pas
		foreach(array_filter(array_column(\ModuleApi::getRoutesPublished(), 'body'), is_array(...)) as $body) {
			$names = [...$names, ...$this->getPaths($body)];
		}

		$this->assertTrue(in_array('payments[12].amountIncludingVat', $names, TRUE), 'les entrées de liste sont lues avec leur chemin');

		$cut = array_values(array_filter($names, fn(string $name): bool => \ApiException::getExcerpt($name.'x') !== $name.'x'));

		$this->assertEquals([], $cut, 'noms publiés que la coupe entame, la borne est à relever');

	}

	public function testExcerptBoundary(): void {

		$whole = str_repeat('é', \ApiException::EXCERPT_LENGTH);

		$this->assertEquals($whole, \ApiException::getExcerpt($whole), 'à la borne, le texte reste entier');
		$this->assertEquals(str_repeat('é', \ApiException::EXCERPT_LENGTH - 1).'…', \ApiException::getExcerpt($whole.'é'), 'au-delà, la coupe se voit et tient dans la borne');

	}

	/** Les noms qu'un schéma publie, chacun avec son chemin : `payments[12].amountIncludingVat`. */
	private function getPaths(array $schema, string $path = ''): array {

		$paths = [];

		foreach($schema['properties'] ?? [] as $name => $property) {

			$pathProperty = ($path === '') ? (string)$name : $path.'.'.$name;
			$paths = [...$paths, $pathProperty, ...$this->getPaths($property, $pathProperty)];

		}

		if(is_array($schema['items'] ?? NULL)) {
			$paths = [...$paths, ...$this->getPaths($schema['items'], $path.'[12]')];
		}

		return $paths;

	}

}
?>

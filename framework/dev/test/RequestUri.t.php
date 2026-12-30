<?php
namespace dev;

/**
 * Le serveur web sert `//hôte/..%2fpage` comme `/page`, et un navigateur lit `//hôte/…` comme l'adresse d'un autre
 * site : une redirection, un rechargement ou l'appel d'un script bâti sur l'adresse de la page partait chez lui,
 * depuis un lien au nom du site. Une page ne s'ouvre donc qu'à une adresse à une seule barre, et une autre méthode
 * lit la sienne ramenée à une barre.
 *
 * L'adresse se joue dans un processus, comme le serveur web la reçoit. Une méthode HTTP inconnue y arrête la requête
 * une fois l'adresse lue, avant qu'une session s'ouvre en base.
 *
 * Lancement : dev/test package=dev file=RequestUri
 */
class RequestUriTest extends \Test {

	private ?string $requestUri = NULL;

	public function setUp(): void {
		$this->requestUri = SERVER('REQUEST_URI', '?string');
	}

	public function tearDown(): void {

		if($this->requestUri === NULL) {
			unset($_SERVER['REQUEST_URI']);
		} else {
			$_SERVER['REQUEST_URI'] = $this->requestUri;
		}

	}

	public function testAPageOpensAtASingleSlash(): void {

		foreach([
			'//evil.example/..%2fpage/?a=//b' => '/evil.example/..%2fpage/?a=//b',
			'///evil.example/' => '/evil.example/',
			// Un navigateur lit une barre inverse comme une barre
			'/\\evil.example/' => '/evil.example/',
		] as $uri => $expected) {

			$_SERVER['REQUEST_URI'] = $uri;

			$this->assertEquals($expected, \HttpRoute::getRedirect('GET'), $uri);
			$this->assertEquals($expected, \HttpRoute::getRedirect('HEAD'), $uri.' en HEAD');
			$this->assertEquals(NULL, \HttpRoute::getRedirect('POST'), $uri.' en POST : un envoi redirigé serait perdu');

		}

		foreach(['/page/a//b?c=//d', '/', ''] as $uri) {

			$_SERVER['REQUEST_URI'] = $uri;

			$this->assertEquals(NULL, \HttpRoute::getRedirect('GET'), '« '.$uri.' » s\'ouvre où elle est');

		}

		$this->assertEquals([301, NULL], $this->getRequest('GET', '//evil.example/'), 'la requête s\'arrête sur la redirection, avant de lire quoi que ce soit');

	}

	public function testTheRequestStaysOnTheSite(): void {

		$url = 'http://localhost';

		$this->assertEquals([405, ['/evil.example/..%2fpage/?a=//b', '/evil.example/..%2fpage/', $url.'/evil.example/..%2fpage/?a=//b']], $this->getRequest('UNKNOWN', '//evil.example/..%2fpage/?a=//b'), 'deux barres');
		$this->assertEquals([405, ['/evil.example/', '/evil.example/', $url.'/evil.example/']], $this->getRequest('UNKNOWN', '/\\/evil.example/'), 'une barre inverse');
		$this->assertEquals([405, ['/page/a//b?c=d', '/page/a//b', $url.'/page/a//b?c=d']], $this->getRequest('UNKNOWN', '/page/a//b?c=d'), 'une adresse ordinaire reste telle quelle');
		$this->assertEquals([405, ['/', '/', $url.'/']], $this->getRequest('UNKNOWN', '/'), 'l\'accueil aussi');

	}

	public function testAReloadStaysOnTheSite(): void {

		$this->assertEquals("Redirect: /evil.example/..%2fpage?a=b&success=user\\Ban::created\n", $this->getReload('//evil.example/..%2fpage?a=b'), 'deux barres');
		$this->assertEquals("Redirect: /evil.example/?success=user\\Ban::created\n", $this->getReload('/\\evil.example/'), 'une barre inverse');
		$this->assertEquals("Redirect: /page?success=user\\Ban::created\n", $this->getReload('/page'), 'une adresse ordinaire');

	}

	private function getReload(string $uri): string {

		$_SERVER['REQUEST_URI'] = $uri;

		try {
			new \ReloadAction('user', 'Ban::created')->run();
		} catch(\RedirectAction $action) {

			ob_start();
			$action->run();

			return ob_get_clean();

		}

		return 'aucune redirection';

	}

	/**
	 * Le code HTTP de la requête, et ses adresses quand elle est allée jusqu'à les lire.
	 */
	private function getRequest(string $method, string $uri): array {

		// La fonction d'arrêt de ce code passe avant celles du cadriciel, et `exit` les retient : seule l'adresse sort
		$code = '
			$_SERVER["SERVER_NAME"] = $_SERVER["HTTP_HOST"] = "localhost";
			$_SERVER["REQUEST_METHOD"] = '.var_export($method, TRUE).';
			$_SERVER["REQUEST_URI"] = '.var_export($uri, TRUE).';
			$_SERVER["QUERY_STRING"] = "limeName=/dev/request-uri";
			$_GET = $_REQUEST = ["limeName" => "/dev/request-uri"];
			register_shutdown_function(function() {
				while(ob_get_level() > 0) {
					ob_end_clean();
				}
				echo json_encode([http_response_code(), defined("LIME_REQUEST") ? [LIME_REQUEST, LIME_REQUEST_PATH, LIME_URL] : NULL]);
				exit;
			});
			require '.var_export(LIME_DIRECTORY.'/framework/lime.php', TRUE).';
		';

		return (array)json_decode($this->runProgram([PHP_BINARY, '-r', $code], getenv())['output'], TRUE);

	}

}
?>

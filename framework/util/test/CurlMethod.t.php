<?php
namespace util;

/**
 * Ce qu'une requête de CurlLib porte en arrivant : sa méthode, son adresse, son contenu, et l'hôte qui la reçoit.
 *
 * Un PATCH ou un PUT parti en GET, son contenu collé à l'adresse, ne lève rien chez l'appelant : seul le serveur le
 * voit. Les requêtes partent donc pour de vrai, vers une écoute de la machine qui note ce qu'elle reçoit.
 *
 * L'écoute répond sous deux noms, `127.0.0.1` et `localhost`, qui sont deux hôtes pour curl : une redirection du
 * premier vers le second joue le départ d'une requête chez un tiers.
 *
 * Lancement : dev/test package=util file=CurlMethod
 */
class CurlMethodTest extends \Test {

	const KEY = 'x-api-key: cle-de-test';

	private string $directory;
	private int $port;
	private mixed $listener = NULL;

	public function init() {

		// L'instance d'une branche pose ce verrou pour tout le processus, et l'écoute est sur la machine
		CurlLib::setLocked(FALSE);

		$this->directory = sys_get_temp_dir().'/curl-method-'.bin2hex(random_bytes(6));
		mkdir($this->directory, 0700);

		file_put_contents($this->directory.'/router.php', '<?php
			file_put_contents(__DIR__."/hits.log", json_encode([
				"method" => $_SERVER["REQUEST_METHOD"],
				"host" => strtok($_SERVER["HTTP_HOST"], ":"),
				"url" => $_SERVER["REQUEST_URI"],
				"key" => $_SERVER["HTTP_X_API_KEY"] ?? NULL,
				"content" => file_get_contents("php://input"),
			])."\n", FILE_APPEND);
			if(preg_match("#^/redirect/([0-9]+)#", $_SERVER["REQUEST_URI"], $match)) {
				header("Location: http://localhost:".$_SERVER["SERVER_PORT"]."/arrived", TRUE, (int)$match[1]);
			}
			echo "reçu";
		');

		$log = $this->directory.'/server.log';

		$this->listener = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:0', $this->directory.'/router.php'],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'w']],
			$pipes
		);

		// Sur le port 0, le système choisit : l'adresse se lit dans la ligne de démarrage
		for($attempt = 0; $attempt < 100; $attempt++) {

			if(preg_match('#http://127\.0\.0\.1:([0-9]+)#', file_get_contents($log), $match)) {
				$this->port = (int)$match[1];
				return;
			}

			usleep(50000);

		}

		throw new \Exception('The local server did not start: '.file_get_contents($log));

	}

	public function setUp() {

		// Les requêtes partent pour de vrai vers l'écoute de la machine, et dev/test referme le réseau avant chaque méthode
		CurlLib::setClosed(FALSE);

		file_put_contents($this->directory.'/hits.log', '');

	}

	public function finalize() {

		if(is_resource($this->listener)) {
			proc_terminate($this->listener);
			proc_close($this->listener);
		}

		remove_tree($this->directory);

	}

	public function testContentIsSentUnderItsMethod(): void {

		foreach(['POST', 'PUT', 'PATCH'] as $mode) {

			$this->setUp();

			[$httpCode, $response] = $this->send('/readers/12', '{"name":"TPE du marché"}', $mode);

			$this->assertEquals(200, $httpCode);
			$this->assertEquals('reçu', $response);
			$this->assertEquals([
				['method' => $mode, 'host' => '127.0.0.1', 'url' => '/readers/12', 'key' => 'cle-de-test', 'content' => '{"name":"TPE du marché"}'],
			], $this->readHits(), $mode.' arrive sous sa méthode, le contenu hors de l\'adresse');

		}

	}

	public function testNestedParametersAreEncoded(): void {

		foreach(['POST', 'PUT', 'PATCH'] as $mode) {

			$this->setUp();

			$this->send('/items', ['name' => 'Tomate', 'sizes' => [1, 2]], $mode);

			$this->assertEquals(['name=Tomate&sizes%5B0%5D=1&sizes%5B1%5D=2'], array_column($this->readHits(), 'content'), $mode);

		}

	}

	public function testDeleteCarriesNoContent(): void {

		foreach([[], '', NULL] as $params) {

			$this->setUp();

			$this->send('/readers/12', $params, 'DELETE');

			$this->assertEquals([
				['method' => 'DELETE', 'host' => '127.0.0.1', 'url' => '/readers/12', 'key' => 'cle-de-test', 'content' => ''],
			], $this->readHits());

		}

		$this->setUp();

		foreach([['reason' => 'perdu'], 'reason=perdu', '[]'] as $params) {
			$this->assertRefused('A DELETE request carries no content', $params, 'DELETE');
		}

		$this->assertEquals([], $this->readHits(), 'un contenu que DELETE perdrait en route est refusé avant de partir');

	}

	public function testUnknownMethodIsRefused(): void {

		foreach(['patch', 'HEAD', ''] as $mode) {
			$this->assertRefused('Unknown HTTP method: '.$mode, [], $mode);
		}

		$this->assertEquals([], $this->readHits(), 'une méthode inconnue ne part pas en GET');

	}

	/**
	 * Un GET suit la redirection, avec les en-têtes de l'appelant : c'est le témoin que l'écoute entendrait une
	 * écriture suivie, et la raison pour laquelle une requête qui porte une clé ne la suit pas.
	 */
	public function testOnlyGetFollowsRedirection(): void {

		$this->assertEquals([200, 'reçu'], $this->send('/redirect/302', [], 'GET'));
		$this->assertEquals(['127.0.0.1', 'localhost'], array_column($this->readHits(), 'host'), 'témoin : le GET arrive chez l\'hôte suivant');
		$this->assertEquals(['cle-de-test', 'cle-de-test'], array_column($this->readHits(), 'key'), 'témoin : la clé y part avec lui');

		foreach(['POST' => 'secret=1', 'PUT' => 'secret=1', 'PATCH' => 'secret=1', 'DELETE' => ''] as $mode => $params) {

			foreach([302, 307, 308] as $code) {

				$this->setUp();

				[$httpCode] = $this->send('/redirect/'.$code, $params, $mode);

				$this->assertEquals($code, $httpCode, $mode.' rend la redirection à son appelant');
				$this->assertEquals(['127.0.0.1'], array_column($this->readHits(), 'host'), $mode.' ne porte ni sa clé ni son contenu chez l\'hôte suivant ('.$code.')');

			}

		}

	}

	public function testCallerDecidesOfTheRedirection(): void {

		$this->assertEquals([302, 'reçu'], $this->send('/redirect/302', [], 'GET', [CURLOPT_FOLLOWLOCATION => FALSE]));
		$this->assertEquals(['127.0.0.1'], array_column($this->readHits(), 'host'), 'un GET qui ne veut pas suivre s\'arrête');

		$this->setUp();

		$this->assertEquals([200, 'reçu'], $this->send('/redirect/307', 'secret=1', 'POST', [CURLOPT_FOLLOWLOCATION => TRUE]));
		$this->assertEquals(['secret=1', 'secret=1'], array_column($this->readHits(), 'content'), 'un POST qui demande à suivre suit, son contenu avec lui');

	}

	private function send(string $path, array|string|null $params, string $mode, array $options = []): array {

		$curl = new CurlLib();

		$response = $curl->exec('http://127.0.0.1:'.$this->port.$path, $params, $mode, $options + [
			CURLOPT_HTTPHEADER => [self::KEY],
			CURLOPT_TIMEOUT => 5,
		]);

		return [$curl->getLastInfos()['httpCode'], $response];

	}

	private function assertRefused(string $message, array|string $params, string $mode): void {

		try {
			$this->send('/refused', $params, $mode);
			$this->assertFail('« '.$mode.' » part');
		} catch(\Exception $e) {
			$this->assertEquals($message, $e->getMessage());
		}

	}

	private function readHits(): array {
		return array_map(fn(string $line) => json_decode($line, TRUE), file($this->directory.'/hits.log', FILE_IGNORE_NEW_LINES));
	}

}
?>

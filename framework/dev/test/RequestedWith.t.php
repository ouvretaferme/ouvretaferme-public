<?php
namespace dev;

/**
 * Le client écrit l'en-tête `X-Requested-With`, et le mode qu'il annonce choisit la réponse d'une page puis se
 * garde dans le journal des erreurs. Seuls les modes connus sont admis, tout autre vaut une requête ordinaire : le
 * navigateur intégré d'une application Android y met le nom de l'application, et recevait du JSON à la place d'une
 * redirection. `cli` n'est pas admis : il montrerait la trace d'une erreur et passerait le refus d'une installation
 * fermée.
 *
 * Chaque en-tête se joue dans un processus, comme le serveur web le reçoit. Une méthode HTTP inconnue y arrête la
 * requête une fois le mode lu, avant qu'une session s'ouvre en base.
 *
 * Lancement : dev/test package=dev file=RequestedWith
 */
class RequestedWithTest extends \Test {

	public function testKnownModesAreKept(): void {

		$this->assertEquals('ajax', $this->getMode('ajax'), 'une requête de l\'interface');
		$this->assertEquals('app', $this->getMode('app'), 'une application');
		$this->assertEquals('api', $this->getMode('api'), 'l\'API');
		$this->assertEquals('XMLHttpRequest', $this->getMode('XMLHttpRequest'), 'un script tiers');

	}

	public function testAnyOtherModeIsAnOrdinaryRequest(): void {

		$this->assertEquals('http', $this->getMode(NULL), 'sans en-tête');
		$this->assertEquals('http', $this->getMode(''), 'un en-tête vide');
		$this->assertEquals('http', $this->getMode('com.duckduckgo.mobile.android'), 'le navigateur intégré d\'une application Android');
		$this->assertEquals('http', $this->getMode('xmlhttprequest'), 'un mode admis sous une autre casse');
		$this->assertEquals('http', $this->getMode('<img src=x onerror=alert(1)>'), 'du HTML');

	}

	public function testTheClientNeverClaimsTheCommandLine(): void {

		$this->assertEquals('http', $this->getMode('cli'), 'cli');

	}

	private function getMode(?string $header): string {

		// La fonction d'arrêt de ce code passe avant celles du cadriciel, et `exit` les retient : seul le mode sort
		$code = '
			$_SERVER["SERVER_NAME"] = $_SERVER["HTTP_HOST"] = "localhost";
			$_SERVER["REQUEST_METHOD"] = "UNKNOWN";
			$_SERVER["REQUEST_URI"] = "/dev/requested-with";
			$_SERVER["QUERY_STRING"] = "limeName=/dev/requested-with";
			$_GET = $_REQUEST = ["limeName" => "/dev/requested-with"];
			$header = '.var_export($header, TRUE).';
			if($header !== NULL) {
				$_SERVER["HTTP_X_REQUESTED_WITH"] = $header;
			}
			register_shutdown_function(function() {
				while(ob_get_level() > 0) {
					ob_end_clean();
				}
				echo \Route::getRequestedWith();
				exit;
			});
			require '.var_export(LIME_DIRECTORY.'/framework/lime.php', TRUE).';
		';

		return $this->runProgram([PHP_BINARY, '-r', $code], getenv())['output'];

	}

}
?>

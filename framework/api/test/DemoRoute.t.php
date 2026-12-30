<?php
namespace api;

/**
 * La démonstration OAuth (`/api/oauth/demo`) ne s'ouvre qu'en dev.
 *
 * Elle mène vers l'autorisation du client `test-client`, puis échange le code et affiche le jeton. Hors dev, la page
 * n'existe pas. La garde se lit sur `ApiSetting::$demoOpen`, que ce test remet à la valeur de la production.
 *
 * Lancement : dev/test package=api file=DemoRoute
 */
class DemoRouteTest extends OAuthTest {

	public function testDemoIsClosedOutsideDev(): void {

		$demoOpenInitial = ApiSetting::$demoOpen;
		ApiSetting::$demoOpen = FALSE;

		try {
			$action = $this->runPage('api/demo', '/api/oauth/demo', 'GET', $this->eUser, []);
		} finally {
			ApiSetting::$demoOpen = $demoOpenInitial;
		}

		$this->assertTrue($action instanceof \NotExistsAction, 'hors dev, la démonstration n\'existe pas ('.get_class($action).')');

	}

	public function testDemoOpensInDev(): void {

		$action = $this->runPage('api/demo', '/api/oauth/demo', 'GET', $this->eUser, []);

		$this->assertTrue($action instanceof \TemporaryRedirectAction, 'en dev, la démonstration mène à l\'autorisation ('.get_class($action).')');

	}

}
?>

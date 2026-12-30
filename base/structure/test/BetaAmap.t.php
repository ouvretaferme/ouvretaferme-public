<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * L'adresse de l'ancienne candidature à l'essai de l'outil AMAP, que gardent des messages déjà envoyés : elle mène à la
 * création d'une AMAP, ouverte à tous depuis le 2026-12-27, et ne reçoit plus de candidature.
 *
 * Décor : l'administrateur de F1.
 *
 * Lancement : dev/test package=structure file=BetaAmap
 */
class BetaAmapTest extends \Test {

	use PageReplayFixture;

	private const EMAIL_USER = 'decor.f1.admin@example.org';

	public function testTheAddressLeadsToTheCreation(): void {

		$eUser = $this->getUser();

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::EMAIL_USER) === FALSE) {
			return;
		}

		foreach(['structure/betaAmap', 'structure/betaAmap:create'] as $path) {

			$thrown = $this->replayPage($path, NULL, 'GET', $eUser, []);

			$this->assertEquals(\PermanentRedirectAction::class, $thrown::class, $path.' ne renvoie nulle part');

			if($thrown instanceof \PermanentRedirectAction) {
				$this->assertEquals('/demarrer/amap', new \ReflectionProperty(\PermanentRedirectAction::class, 'url')->getValue($thrown), $path.' ne mène pas à la création d\'une AMAP');
			}

			$thrown = $this->replayPage($path, NULL, 'GET', new \user\User(), []);

			$this->assertFalse($thrown instanceof \PermanentRedirectAction, $path.' : un visiteur ne passe pas par la connexion');

		}

	}

	public function testNoApplicationIsReceived(): void {

		$eUser = $this->getUser();

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::EMAIL_USER) === FALSE) {
			return;
		}

		$count = BetaAmapLib::count();
		$thrown = $this->replayPage('structure/betaAmap:doCreate', NULL, 'POST', $eUser, ['amapName' => 'AMAP du décor']);

		$this->assertFalse($thrown instanceof \RedirectAction, 'une candidature est encore reçue');
		$this->assertEquals($count, BetaAmapLib::count(), 'une candidature est encore enregistrée');

	}

	private function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_USER)
			->get();

	}

}
?>

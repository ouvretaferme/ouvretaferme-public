<?php
namespace session;

/**
 * Une écriture de session faite en ligne de commande crée `$_SESSION` pour le reste du processus : la classe de test
 * suivante, qui joue une requête HTTP sans session, en hériterait. La passe de tests appelle `SessionLib::reset()`
 * avant chaque classe (`dev/test`, `dev/apiTest`), et un test qui joue une page l'appelle pour refermer la session
 * qu'elle a ouverte.
 *
 * Lancement : dev/test package=session file=SessionReset
 */
class SessionResetTest extends \Test {

	public function testAWrittenSessionIsGone(): void {

		$requestedWith = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $requestedWith->getValue();

		SessionLib::set('sessionResetTest', 1);

		try {

			$requestedWith->setValue(NULL, 'http');
			$this->assertEquals(TRUE, SessionLib::isInitialized(), 'témoin : l\'écriture a laissé une session au processus');

			$requestedWith->setValue(NULL, $requestedWithInitial);
			SessionLib::reset();

			$requestedWith->setValue(NULL, 'http');
			$this->assertEquals(FALSE, SessionLib::isInitialized(), 'le processus n\'a plus de session');

		} finally {
			$requestedWith->setValue(NULL, $requestedWithInitial);
		}

	}

	/** La session que la page jouée par un test a ouverte : elle se referme sans enregistrer ce que la page y a mis. */
	public function testAnOpenedSessionIsClosed(): void {

		$directory = sys_get_temp_dir().'/session-reset-test-'.uniqid();
		mkdir($directory);

		$pathInitial = session_save_path();
		session_save_path($directory);

		try {

			session_start();
			SessionLib::set('sessionResetTest', 1);

			$this->assertEquals(PHP_SESSION_ACTIVE, session_status(), 'témoin : une session est ouverte');

			SessionLib::reset();

			$this->assertEquals(PHP_SESSION_NONE, session_status(), 'la session est refermée');
			$this->assertEquals('', session_id(), 'la suivante ne reprend pas son identifiant');
			$this->assertEquals([0], array_map(filesize(...), glob($directory.'/sess_*')), 'rien n\'est enregistré');

		} finally {

			if(session_status() === PHP_SESSION_ACTIVE) {
				session_abort();
			}

			session_save_path($pathInitial);
			remove_tree($directory);

		}

	}

	public function testOnlyATestResets(): void {

		$requestedWith = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $requestedWith->getValue();

		$message = NULL;

		try {

			$requestedWith->setValue(NULL, 'http');
			SessionLib::reset();

		} catch(\Exception $e) {
			$message = $e->getMessage();
		} finally {
			$requestedWith->setValue(NULL, $requestedWithInitial);
		}

		$this->assertEquals('Session can only be reset by a test', $message, 'une requête HTTP ne retire pas la session');

	}

	public function testTheTestRunResetsBeforeEachClass(): void {

		$requestedWith = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $requestedWith->getValue();

		SessionLib::set('sessionResetTest', 1);

		// Les remises à zéro de la passe qui tourne, celles que `dev/test` a enregistrées
		\dev\TestLib::reset(\dev\TestLib::FILE);

		try {

			$requestedWith->setValue(NULL, 'http');
			$this->assertEquals(FALSE, SessionLib::isInitialized(), 'la passe retire la session avant chaque classe');

		} finally {
			$requestedWith->setValue(NULL, $requestedWithInitial);
		}

		// `dev/apiTest` enregistre les siennes à part, et ne se joue pas depuis `dev/test`
		$this->assertEquals(
			1,
			substr_count(file_get_contents(LIME_DIRECTORY.'/framework/dev/page/apiTest.p.php'), '\session\SessionLib::reset()'),
			'dev/apiTest enregistre la même remise à zéro'
		);

	}

}

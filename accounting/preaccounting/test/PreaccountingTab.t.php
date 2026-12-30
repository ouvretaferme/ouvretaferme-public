<?php
namespace preaccounting;

/**
 * L'onglet de la précomptabilité voyage dans l'adresse et se garde en session : seul un onglet que
 * l'écran connaît est rendu et gardé, un autre vaut comme s'il n'avait pas été demandé.
 *
 * Lancement : dev/test package=preaccounting file=PreaccountingTab
 */
class PreaccountingTabTest extends \Test {

	private const TYPE = 'test';
	private const SESSION_KEY = 'preaccounting-'.self::TYPE.'-tab';
	private const UNKNOWN = '"><img src=x onerror=alert(1)>';

	public function testUnknownTabFallsBackToDefault(): void {

		try {

			\session\SessionLib::delete(self::SESSION_KEY);

			$this->assertEquals('product', PreaccountingLib::determineTab(self::TYPE, self::UNKNOWN, 2, 1), 'un onglet inconnu rend l\'onglet par défaut');
			$this->assertEquals('product', \session\SessionLib::get(self::SESSION_KEY), 'la session garde l\'onglet par défaut, pas l\'onglet inconnu');

		} finally {
			\session\SessionLib::delete(self::SESSION_KEY);
		}

	}

	public function testUnknownTabKeepsSessionTab(): void {

		try {

			\session\SessionLib::set(self::SESSION_KEY, 'payment');

			$this->assertEquals('payment', PreaccountingLib::determineTab(self::TYPE, self::UNKNOWN, 2, 1), 'un onglet inconnu laisse l\'onglet gardé en session');
			$this->assertEquals('payment', \session\SessionLib::get(self::SESSION_KEY), 'la session n\'enregistre pas l\'onglet inconnu');

		} finally {
			\session\SessionLib::delete(self::SESSION_KEY);
		}

	}

	// Une session ouverte avant la liste des onglets peut garder un onglet inconnu.
	public function testUnknownSessionTabIsDropped(): void {

		try {

			\session\SessionLib::set(self::SESSION_KEY, self::UNKNOWN);

			$this->assertEquals('product', PreaccountingLib::determineTab(self::TYPE, NULL, 2, 1), 'un onglet inconnu gardé en session rend l\'onglet par défaut');
			$this->assertEquals('product', \session\SessionLib::get(self::SESSION_KEY), 'l\'onglet inconnu quitte la session');

		} finally {
			\session\SessionLib::delete(self::SESSION_KEY);
		}

	}

	public function testKnownTabIsKept(): void {

		try {

			\session\SessionLib::delete(self::SESSION_KEY);

			$this->assertEquals('payment', PreaccountingLib::determineTab(self::TYPE, 'payment', 2, 1), 'un onglet connu est rendu');
			$this->assertEquals('payment', \session\SessionLib::get(self::SESSION_KEY), 'un onglet connu est gardé en session');

		} finally {
			\session\SessionLib::delete(self::SESSION_KEY);
		}

	}

}
?>

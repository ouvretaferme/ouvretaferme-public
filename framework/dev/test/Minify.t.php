<?php
namespace dev;

/**
 * `MinifyLib` et la page `/minify` : ce qu'elle accepte d'une liste composée dans l'adresse, et ce qu'elle
 * accepte d'écrire sur le disque.
 *
 * Lancement : dev/test package=dev file=Minify
 */
class MinifyTest extends \Test {

	public function testFilePath(): void {

		$this->assertEquals(LIME_DIRECTORY.'/framework/util/static/js/ajax.js', MinifyLib::getFilePath('util:js/ajax', 'js'));

		// La forme que compose ajax.js en navigation, préfixée de l'app du package
		$this->assertEquals(LIME_DIRECTORY.'/framework/util/static/js/ajax.js', MinifyLib::getFilePath('framework/util:js/ajax', 'js'));
		$this->assertEquals(LIME_DIRECTORY.'/crop/series/static/js/series.js', MinifyLib::getFilePath('crop/series:js/series', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('main/util:js/ajax', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('/util:js/ajax', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('a/framework/util:js/ajax', 'js'));

		// Ces deux formes, et rien d'autre
		$this->assertEquals(NULL, MinifyLib::getFilePath('main:', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('util', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('util:js/../../secret', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('util:js/ajax?x', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('x util:js/ajax', 'js'));
		$this->assertEquals(NULL, MinifyLib::getFilePath('packageInconnu:js/ajax', 'js'));

	}

	public function testIsFull(): void {

		$directory = sys_get_temp_dir().'/otf-minify-'.bin2hex(random_bytes(6));

		$this->assertFalse(MinifyLib::isFull($directory, 3, 100));

		mkdir($directory);

		try {

			file_put_contents($directory.'/a.js', str_repeat('a', 40));
			file_put_contents($directory.'/b.js', str_repeat('b', 40));

			$this->assertFalse(MinifyLib::isFull($directory, 3, 100));

			// Le nombre de fichiers
			$this->assertTrue(MinifyLib::isFull($directory, 2, 100));

			// Les octets, sous le nombre de fichiers
			file_put_contents($directory.'/b.js', str_repeat('b', 60));
			$this->assertTrue(MinifyLib::isFull($directory, 3, 100));

		} finally {
			remove_tree($directory);
		}

	}

	/** Une installation qui ne minifie pas ne sert pas la page, que personne n'y demande. */
	public function testPageClosedWithoutMinify(): void {

		$version = 'test'.bin2hex(random_bytes(6));

		ob_start();

		try {
			$action = $this->runPage($version, minify: FALSE);
		} finally {
			$output = ob_get_clean();
		}

		$this->assertEquals([\StatusAction::class, "404 Not Found\n"], [$action::class, $output]);
		$this->assertFalse(is_dir($this->getDirectory($version)));

	}

	/** Une adresse qu'aucune page n'écrit reçoit un 410, sans ligne au journal des erreurs. */
	public function testUnknownNameIsGone(): void {

		foreach(['sansextension', 'app.js.map', 'app.', MinifyLib::buildFilename(['util:js/ajax'], 'map')] as $filename) {

			ob_start();

			try {
				$action = $this->runPage('test'.bin2hex(random_bytes(6)), $filename);
			} finally {
				$output = ob_get_clean();
			}

			$this->assertEquals([\StatusAction::class, "410 Gone\n"], [$action::class, $output], $filename);

		}

	}

	/**
	 * Sans version posée par le serveur, la page prend celle de l'en-tête `X-Asset-Version`. Un visiteur en changerait à
	 * chaque requête, et la limite de `MinifyLib::isFull()` vaut par version.
	 */
	public function testVersionFromTheRequestWritesNothing(): void {

		$version = 'test'.bin2hex(random_bytes(6));

		$this->assertFalse(\Asset::isVersionFixed(), 'témoin : aucune version posée par le serveur');

		try {

			$action = $this->runPage($version);

			$this->assertEquals(\DataAction::class, $action::class);
			$this->assertTrue(str_contains($action->get(), 'Ajax.Query = class'), 'la page sert le script');
			$this->assertFalse(is_dir($this->getDirectory($version)), 'et n\'écrit rien');

		} finally {
			remove_tree($this->getDirectory($version));
		}

	}

	/** La version du serveur garde le fichier construit, que le serveur web sert ensuite lui-même. */
	public function testVersionFromTheServerIsWritten(): void {

		$version = 'test'.bin2hex(random_bytes(6));

		\Asset::setVersion($version);

		try {

			$action = $this->runPage($version);

			$this->assertEquals(\DataAction::class, $action::class);
			$this->assertEquals([$action->get()], array_map(file_get_contents(...), glob($this->getDirectory($version).'/*')), 'le fichier écrit est celui que la page sert');

		} finally {

			new \ReflectionProperty(\Asset::class, 'version')->setValue(NULL, NULL);

			remove_tree($this->getDirectory($version));

		}

	}

	/** Demande ajax.js à la page, sous la version de l'en-tête, comme un visiteur qui compose l'adresse. */
	private function runPage(string $version, ?string $filename = NULL, bool $minify = TRUE): \Action {

		$minifyBefore = DevSetting::$minify;
		[$getBefore, $serverBefore] = [$_GET, $_SERVER];

		DevSetting::$minify = $minify;
		$_GET = ['version' => $version, 'filename' => $filename ?? MinifyLib::buildFilename(['util:js/ajax'], 'js'), 'm' => 'util:js/ajax'];
		$_SERVER['HTTP_X_ASSET_VERSION'] = $version;

		try {
			\Page::execute([['dev/minify', '/minify/{version}/{filename}', [], NULL]], new \stdClass());
		} catch(\Action $action) {
			return $action;
		} finally {
			DevSetting::$minify = $minifyBefore;
			[$_GET, $_SERVER] = [$getBefore, $serverBefore];
		}

		throw new \Exception('/minify n\'a levé aucune action');

	}

	private function getDirectory(string $version): string {
		return DevSetting::MINIFY_DIRECTORY.'/main/'.$version;
	}

}
?>

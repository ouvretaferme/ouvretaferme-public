<?php
namespace util;

/**
 * `Ajax.Navigation` inscrit l'adresse d'un lien dans l'historique, et les scripts de la page repartent de
 * `location.pathname`. Elle ne suit donc que l'adresse d'une page du site, à une seule barre : un lien qu'elle refuse
 * est laissé au navigateur, qui le résout ou suit la redirection du serveur (`HttpRoute::getRedirect()`).
 *
 * Lancement : dev/test package=util file=AjaxUrl
 */
class AjaxUrlTest extends \Test {

	private const ORIGIN = 'https://www.exemple.test';

	public function testAPageOfTheSiteIsFollowed(): void {

		$this->assertUrls(TRUE, [
			'/doc',
			'/doc?url=//autre.example/',
			'/doc//suite',
			self::ORIGIN.'/doc',
		]);

	}

	public function testAnotherSiteIsLeftToTheBrowser(): void {

		$this->assertUrls(FALSE, [
			'//autre.example/',
			'/\\autre.example/',
			'https://autre.example/',
			self::ORIGIN.'.autre.example/',
			self::ORIGIN.'%2eautre.example/',
		]);

	}

	/**
	 * L'adresse est bien sur le site, mais son chemin se lit comme celle d'un autre.
	 */
	public function testADoubleSlashOnTheSiteIsLeftToTheBrowser(): void {

		$this->assertUrls(FALSE, [
			self::ORIGIN.'//autre.example/..%2fdoc',
			self::ORIGIN.'/\\autre.example/..%2fdoc',
			self::ORIGIN.'/.//autre.example/..%2fdoc',
			'/.//autre.example/..%2fdoc',
		]);

	}

	private function assertUrls(bool $expected, array $urls): void {

		$valid = $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/ajax.js').', "utf8");

			const context = vm.createContext({
				URL,
				window: {
					addEventListener: () => {},
					location: {origin: '.json_encode(self::ORIGIN).', href: '.json_encode(self::ORIGIN.'/boutique').'}
				},
				document: {delegateEventListener: () => {}, addEventListener: () => {}, dispatchEvent: () => {}},
				CustomEvent: class {},
				HTMLFormElement: class {}
			});

			vm.runInContext(source + ";globalThis.Ajax = Ajax;", context);

			process.stdout.write(JSON.stringify('.json_encode($urls).'.map(url => context.Ajax.Navigation.isUrlValid(url))));
		');

		$this->assertEquals(array_fill_keys($urls, $expected), array_combine($urls, $valid));

	}

}
?>

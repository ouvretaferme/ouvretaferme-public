<?php
namespace util;

/**
 * L'adresse d'une requête GET : les appelants existants gardent le `?` que les paramètres ajoutent,
 * même vides, et seul un appelant qui l'a demandé (CurlLib::setUrlAsIs()) envoie l'adresse telle quelle.
 * Cette adresse se lit dans buildUrl(), par une sous-classe, sans requête.
 *
 * La fermeture que dev/test pose avant chaque méthode (CurlLib::setClosed()) : `setLocked(FALSE)`, par
 * lequel un test range son propre verrou, ne la lève pas, et `setClosed(FALSE)` la lève. Aucune requête ne
 * sort du poste : l'hôte refusé est en `.invalid`, et l'ouverture vise un port fermé de la machine.
 *
 * Lancement : dev/test package=util file=Curl
 */
class CurlTest extends \Test {

	public function testBuildUrl(): void {

		$curl = new CurlUrlTest();

		$this->assertEquals('https://example.org/page?', $curl->getUrl('https://example.org/page', []), 'l\'adresse des appelants existants ne change pas');
		$this->assertEquals('https://example.org/page?a=1', $curl->getUrl('https://example.org/page', ['a' => 1]));
		$this->assertEquals('https://example.org/page?b=2&a=1', $curl->getUrl('https://example.org/page?b=2', 'a=1'));

		$curl->setUrlAsIs(TRUE);

		$this->assertEquals('https://example.org/page', $curl->getUrl('https://example.org/page', []), 'telle que l\'appelant l\'écrit');
		$this->assertEquals('https://example.org/page?b=2', $curl->getUrl('https://example.org/page?b=2', ''));

		$this->assertEquals('https://example.org/page?', new CurlUrlTest()->getUrl('https://example.org/page', []), 'le réglage tient à l\'instance');

		try {
			$curl->getUrl('https://example.org/page', ['a' => 1]);
			$this->assertFail('une adresse telle quelle ne porte aucun paramètre');
		} catch(\Exception $e) {
			$this->assertPass();
		}

	}

	public function testUnlockingLeavesTheNetworkClosed(): void {

		CurlLib::setLocked(TRUE);
		CurlLib::setLocked(FALSE);

		$this->assertEquals('HTTP requests are locked, closed.invalid cannot be reached', $this->getRefusal('http://closed.invalid/')?->getMessage(), 'lever $locked ne rouvre pas le réseau');

	}

	public function testATestOpensTheNetwork(): void {

		CurlLib::setClosed(FALSE);

		$e = $this->getRefusal('http://127.0.0.1:1/');

		$this->assertTrue($e instanceof CurlException, 'la requête est remise à curl');
		$this->assertEquals(CURLE_COULDNT_CONNECT, $e?->getCode(), 'que le port fermé refuse');

	}

	private function getRefusal(string $url): ?\Exception {

		try {
			new CurlLib()->exec($url, []);
		} catch(\Exception $e) {
			return $e;
		}

		return NULL;

	}

}

class CurlUrlTest extends CurlLib {

	public function getUrl(string $url, $params): string {
		return $this->buildUrl($url, $params);
	}

}
?>

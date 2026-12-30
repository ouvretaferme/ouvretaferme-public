<?php
namespace website;

/**
 * Un menu qui ne cite plus aucune page propose toutes les pages du site à l'ajout.
 *
 * Les pages déjà au menu s'écartent du choix par un `NOT IN` : sur une liste vide, l'ORM écrit `(0)`, qui écartait
 * toutes les pages, et le panneau d'ajout disait « déjà toutes ajoutées » à un menu qui n'en portait aucune.
 *
 * Le décor vient de `amap\DistributionFixtureTest`, qui ouvre une transaction par méthode : le site d'une AMAP naît
 * avec ses six pages au menu.
 *
 * Lancement : dev/test package=website file=WebpageMenuEmpty
 */
class WebpageMenuEmptyTest extends \amap\DistributionFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connect(self::USER);

	}

	public function testEmptyMenuOffersEveryPage(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$eWebsite = new Website([
			'structure' => $eStructure,
			'eWebsiteDomain' => new \reference\WebsiteDomain(['structure' => $eStructure])
		]);

		$fw = new \FailWatch();

		$eWebsite['eWebsiteDomain']->build(\reference\WebsiteDomainLib::getPropertiesCreate(), ['internalDomain' => 'zztest'.uniqid()]);
		$eWebsite->build(WebsiteLib::getPropertiesCreate(), ['name' => 'zzTest site']);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('site refusé : '.json_encode($fw->get())));

		WebsiteLib::create($eWebsite);

		$eWebsite = WebsiteLib::getByStructure($eStructure);

		$pages = WebpageLib::getByWebsite($eWebsite)->count();

		$this->assertTrue($pages > 0, 'le site d\'une AMAP naît avec ses pages');
		$this->assertEquals(0, WebpageLib::getByWebsiteForMenu($eWebsite)->count(), 'les pages au menu ne se proposent pas');

		// Retirées une à une, comme le fait le bouton de suppression d'une entrée du menu.
		$cMenu = Menu::model()
			->select(Menu::getSelection())
			->whereWebsite($eWebsite)
			->whereWebpage('!=', NULL)
			->getCollection();

		foreach($cMenu as $eMenu) {
			MenuLib::delete($eMenu);
		}

		$this->assertEquals($pages, WebpageLib::getByWebsiteForMenu($eWebsite)->count(), 'un menu sans page propose toutes les pages du site');

	}

}
?>

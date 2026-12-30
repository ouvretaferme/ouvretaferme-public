<?php
namespace website;

/**
 * Supprimer une page emporte son entrée de menu avec les sous-entrées rangées sous elle.
 *
 * Laissées sous un parent effacé, les sous-entrées ne paraissaient plus dans aucun arbre du menu, ni sur le site ni
 * dans l'éditeur, et le réordonnancement du menu, qui compare les positions postées à toutes les entrées du site
 * (`MenuLib::updatePositions()`), se refusait ensuite pour toujours.
 *
 * Le décor vient de `amap\DistributionFixtureTest`, qui ouvre une transaction par méthode : le site d'une AMAP naît
 * avec ses six pages, dont « Producteurs », que l'on supprime.
 *
 * Lancement : dev/test package=website file=WebpageDeleteMenu
 */
class WebpageDeleteMenuTest extends \amap\DistributionFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connect(self::USER);

	}

	public function testChildrenLeaveWithTheirPage(): void {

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

		$eMenuParent = MenuLib::getByWebsite($eWebsite, onlyActive: FALSE)->find(fn(Menu $eMenu) => $eMenu['label'] === 'Producteurs')->first();

		$this->assertTrue($eMenuParent !== NULL, 'le site d\'une AMAP naît avec l\'entrée « Producteurs »');

		// Une sous-entrée vers une adresse externe, comme le panneau d'ajout au menu la pose.
		$eMenuChild = new Menu([
			'website' => $eWebsite,
			'webpage' => new Webpage(),
			'url' => 'https://example.org/',
			'label' => 'zzSous-entrée',
			'parent' => $eMenuParent,
		]);

		MenuLib::create($eMenuChild);

		$this->assertEquals(1, Menu::model()->whereParent($eMenuParent)->count(), 'la sous-entrée est posée');

		$eWebpage = Webpage::model()
			->select(['id', 'website', 'template' => ['fqn']])
			->whereId($eMenuParent['webpage']['id'])
			->get();

		WebpageLib::delete($eWebpage);

		$this->assertEquals(0, Menu::model()->whereWebsite($eWebsite)->whereParent($eMenuParent)->count(), 'une sous-entrée reste sous une entrée effacée');

		$visible = 0;

		foreach(MenuLib::getByWebsite($eWebsite, onlyActive: FALSE) as $eMenu) {
			$visible += 1 + $eMenu['cMenuChild']->count();
		}

		$this->assertEquals(Menu::model()->whereWebsite($eWebsite)->count(), $visible, 'chaque entrée du site paraît dans l\'arbre du menu');

	}

}
?>

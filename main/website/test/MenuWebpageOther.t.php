<?php
namespace website;

/**
 * Une entrée du menu mène à une page du même site, et les actualités se rangent sans égalité.
 *
 * Une personne qui tient la communication de deux structures pouvait poster la page de l'une dans le menu de l'autre :
 * le lien menait à une adresse que le site n'a pas.
 *
 * Le décor vient de `amap\DistributionFixtureTest`, qui ouvre une transaction par méthode : le site d'une AMAP naît
 * avec ses pages.
 *
 * Lancement : dev/test package=website file=MenuWebpageOther
 */
class MenuWebpageOtherTest extends \amap\DistributionFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connect(self::USER);

	}

	public function testAPageOfAnotherSiteIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eWebsite = $this->createWebsite();
		$eWebpage = WebpageLib::getByWebsite($eWebsite)->first();

		$this->assertEquals([], $this->getFails($eWebsite, $eWebpage), 'une page du site est acceptée');

		// Le même compte écrit la page, seul le site du menu change
		$this->assertEquals(['Menu::webpage.check'], $this->getFails(new Website(['id' => $eWebsite['id'] + 1, 'structure' => $eWebsite['structure']]), $eWebpage), 'une page d\'un autre site est refusée');

	}

	/** Deux actualités de la même heure gardent chacune leur page. */
	public function testNewsOfTheSameHourArePaged(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eWebsite = $this->createWebsite();
		$ids = [];

		foreach(range(1, 4) as $position) {

			$eNews = new News([
				'website' => $eWebsite,
				'structure' => $eWebsite['structure'],
				'title' => 'Actualité '.$position,
				'content' => '<p>Texte</p>',
				'status' => News::READY,
				'publishedAt' => '2026-12-01 10:00:00',
			]);

			NewsLib::create($eNews);

			$ids[] = $eNews['id'];

		}

		$found = [];

		foreach([0, 1] as $page) {
			[$cNews] = NewsLib::getByWebsite($eWebsite, $page, 2);
			array_push($found, ...array_values($cNews->getIds()));
		}

		$this->assertEquals(array_reverse($ids), $found, 'à la même heure, la plus récente d\'abord, chacune une fois');

	}

	private function getFails(Website $eWebsite, Webpage $eWebpage): array {

		$fw = new \FailWatch();
		new Menu(['website' => $eWebsite, 'structure' => $eWebsite['structure']])->build(['webpage'], ['webpage' => $eWebpage['id']], new \PropertyList('create'));

		return array_column($fw->get(), 1);

	}

	private function createWebsite(): Website {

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

		return WebsiteLib::getByStructure($eStructure);

	}

}
?>

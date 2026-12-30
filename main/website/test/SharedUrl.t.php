<?php
namespace website;

/**
 * L'adresse qu'une page de site donne à partager (`og:url`). Messenger ouvre l'adresse que la page déclare, pas celle
 * qu'on a collée : sous l'hôte du logiciel, le chemin d'un site n'est servi par aucune route.
 *
 * Deux contrôles :
 * 1. le nom du site, déjà dans le chemin de la requête, ne se répète pas dans l'adresse ;
 * 2. le gabarit des sites déclare cette adresse.
 *
 * L'adresse d'un site qui a son propre domaine ne se rend qu'en production (`WebsiteUi::url()`).
 *
 * Isolation : rien n'est lu ni écrit en base.
 *
 * Lancement : dev/test package=website file=SharedUrl
 */
class SharedUrlTest extends \Test {

	public function testTheNameOfTheSiteIsNotRepeated(): void {

		$eWebsiteDomain = $this->getDomain();
		$site = 'http://'.WebsiteUi::domain().'/zztest-site';

		$this->assertEquals($site.'/contact', WebsiteUi::getSharedUrl($eWebsiteDomain, '/zztest-site/contact'), 'une page lue sous l\'hôte des sites');
		$this->assertEquals($site.'/', WebsiteUi::getSharedUrl($eWebsiteDomain, '/zztest-site/'), 'l\'accueil du site');
		$this->assertEquals($site.'/contact', WebsiteUi::getSharedUrl($eWebsiteDomain, '/contact'), 'une page lue sous le domaine du site');
		$this->assertEquals($site.'/zztest-site-2/a', WebsiteUi::getSharedUrl($eWebsiteDomain, '/zztest-site-2/a'), 'un chemin qui commence comme le nom sans l\'être');

	}

	public function testTheTemplateDeclaresIt(): void {

		$data = new \stdClass();
		$data->eWebsite = new Website([
			'eWebsiteDomain' => $this->getDomain()
		]);

		$template = new \ReflectionClass(\WebsiteTemplate::class)->newInstanceWithoutConstructor();
		$template->setData($data);

		[, , , , $ogUrl] = new \ReflectionMethod(\WebsiteTemplate::class, 'getOg')->invoke($template);

		$this->assertEquals(WebsiteUi::getSharedUrl($this->getDomain()), $ogUrl, 'la page d\'un site se partage à l\'adresse du site');
		$this->assertDiffer(\Lime::getUrl().LIME_REQUEST_PATH, $ogUrl, 'et non à celle du logiciel');

	}

	private function getDomain(): \reference\WebsiteDomain {
		return new \reference\WebsiteDomain([
			'id' => 1,
			'domain' => NULL,
			'domainStatus' => NULL,
			'internalDomain' => 'zztest-site',
		]);
	}

}
?>

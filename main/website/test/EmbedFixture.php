<?php
namespace website;

/**
 * Ce que les tests d'un bloc posé sur un site internet partagent : le site créé avec Ouvretaferme, et la page d'un autre site
 * où le script d'un bloc s'exécute.
 *
 * Un trait, pour des tests de packages différents. Il vit hors d'un `.t.php`, que le lanceur instancierait
 * (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait EmbedFixture {

	/** Le site de la structure ouverte, sans page. */
	protected function createWebsite(\structure\Structure $eStructure): void {

		$eWebsite = new Website([
			'structure' => $eStructure,
			'eWebsiteDomain' => new \reference\WebsiteDomain(['structure' => $eStructure])
		]);

		$fw = new \FailWatch();

		$eWebsite['eWebsiteDomain']->build(\reference\WebsiteDomainLib::getPropertiesCreate(), ['internalDomain' => 'zzcodes'.uniqid()]);
		$eWebsite->build(WebsiteLib::getPropertiesCreate(), ['name' => 'zzCodes site']);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('site refusé : '.json_encode($fw->get())));

		WebsiteLib::create($eWebsite);

	}

	/**
	 * Ce que l'autre site porte une fois `$script` exécuté sous node, sa page réduite à ce que le script y touche : les
	 * feuilles posées dans son en-tête et le contenu de ses éléments, par identifiant.
	 */
	protected function runEmbed(string $script): ?array {

		return $this->evalNode('const script = '.json_encode($script).';'.<<<'JS'


		const page = {links: [], blocks: {}};

		const document = {
			createElement: tag => ({tag}),
			getElementsByTagName: tag => (tag === 'head') ? [{appendChild: element => page.links.push(element)}] : [],
			getElementById: id => ({set innerHTML(html) { page.blocks[id] = html; }}),
		};

		new Function('document', script)(document);

		process.stdout.write(JSON.stringify(page));
JS);

	}

}
?>

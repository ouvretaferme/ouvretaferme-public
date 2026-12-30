<?php
namespace website;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le menu du site, que la personne range depuis l'onglet « Menu » de son site internet.
 *
 * Ce qui s'y prouve :
 * 1. l'ordre et le parent envoyés par l'éditeur sont ceux que le site relit ;
 * 2. une entrée qui porte un sous-menu ne descend pas d'un niveau, même par un envoi écrit à la main, et le refus
 *    n'écrit rien ;
 * 3. « Ouvrir le lien » n'est que sur l'entrée qui mène à un autre site, à son adresse ;
 * 4. la question du retrait nomme l'entrée, échappée, et dit si un sous-menu part avec elle, au bureau, dans le menu de la
 *    ligne et sous le glissé ;
 * 5. les ajouts d'une entrée vont dans son sous-menu, et nulle part ailleurs.
 *
 * Ce que le script fait de la place d'une entrée (gestes montrés, entrées qui peuvent la recevoir, décalage du pointeur)
 * ne s'y joue pas : cela se voit dans un navigateur.
 *
 * Le décor vient de `amap\DistributionFixtureTest`, qui ouvre une transaction par méthode.
 *
 * Lancement : dev/test package=website file=MenuEditor
 */
class MenuEditorTest extends \amap\DistributionFixtureTest {

	use \structure\PageReplayFixture;

	public function setUp(): void {

		parent::setUp();

		$this->connect(self::USER);

	}

	public function testTheOrderAndTheParentAreSaved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eWebsite = $this->createWebsite();
		$ids = $this->createMenus($eWebsite);

		// L'ordre envoyé n'est jamais celui de la création, que rendrait une position perdue
		$this->post($eWebsite, [[$ids['Contact'], NULL], [$ids['Horaires'], $ids['Contact']], [$ids['Boutique'], $ids['Contact']]]);

		$this->assertEquals([['Contact', ['Horaires', 'Boutique']]], $this->getTree($eWebsite), 'deux entrées rangées sous la troisième, dans l\'ordre envoyé');

		$this->post($eWebsite, [[$ids['Contact'], NULL], [$ids['Boutique'], $ids['Contact']], [$ids['Horaires'], NULL]]);

		$this->assertEquals([['Contact', ['Boutique']], ['Horaires', []]], $this->getTree($eWebsite), 'une entrée sortie du sous-menu, placée après');

	}

	public function testAnEntryWithASubmenuStaysAtTheTop(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eWebsite = $this->createWebsite();
		$ids = $this->createMenus($eWebsite);

		$this->post($eWebsite, [[$ids['Boutique'], NULL], [$ids['Horaires'], $ids['Boutique']], [$ids['Contact'], NULL]]);

		$expected = [['Boutique', ['Horaires']], ['Contact', []]];

		$this->assertEquals($expected, $this->getTree($eWebsite), 'le sous-menu est posé');

		$fw = new \FailWatch();

		$this->send($eWebsite, [[$ids['Contact'], NULL], [$ids['Boutique'], $ids['Contact']], [$ids['Horaires'], $ids['Boutique']]]);

		$this->assertEquals(['Menu::positions.depth'], array_column($fw->get(), 1), 'un troisième niveau est refusé');
		$this->assertEquals($expected, $this->getTree($eWebsite), 'et rien ne bouge');

	}

	public function testTheGesturesOfAnEntry(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eWebsite = $this->createWebsite();
		$ids = $this->createMenus($eWebsite);
		$idAnd = $this->createMenu($eWebsite, 'Pain & "miel"', NULL);

		$this->post($eWebsite, [[$ids['Boutique'], NULL], [$ids['Horaires'], $ids['Boutique']], [$ids['Contact'], NULL], [$idAnd, NULL]]);

		$editor = \Dom\HTMLDocument::createFromString(
			'<!DOCTYPE html><body>'.new ManageUi()->getMenu($eWebsite, WebpageLib::getByWebsite($eWebsite), MenuLib::getByWebsite($eWebsite, onlyActive: FALSE)).'</body>'
		);

		$confirms = [
			$ids['Boutique'] => 'Retirer « Boutique » et son sous-menu ?',
			$ids['Horaires'] => 'Retirer « Horaires » du menu ?',
			$ids['Contact'] => 'Retirer « Contact » du menu ?',
			$idAnd => 'Retirer « Pain & "miel" » du menu ?',
		];

		$this->assertEquals(count($confirms), $editor->querySelectorAll('[data-menu]')->length, 'chaque entrée est dans l\'éditeur');

		// L'arbre que le script lit puis enregistre, une liste par entrée, vide sans sous-menu
		$getEntries = fn(string $list) => array_map(fn($entry) => $entry->getAttribute('data-menu-name'), iterator_to_array($editor->querySelectorAll($list.' > [data-menu]')));
		$getList = fn(int $id) => '[data-menu="'.$id.'"] > .util-deck-branch > [data-menu-list]';

		$tree = $this->getTree($eWebsite);

		$this->assertEquals(['Boutique', 'Contact', 'Pain & "miel"'], array_column($tree, 0), 'trois entrées au premier niveau');
		$this->assertEquals(array_column($tree, 0), $getEntries('#website-menu-editor > [data-menu-list]'), 'l\'éditeur les range comme la base');

		$children = [];

		foreach(array_keys($confirms) as $id) {
			$this->assertEquals(1, $editor->querySelectorAll($getList($id))->length, $id.' : une liste où ranger des entrées');
			$children[$id] = $getEntries($getList($id));
		}

		$this->assertEquals([$ids['Boutique'] => ['Horaires'], $ids['Horaires'] => [], $ids['Contact'] => [], $idAnd => []], $children, 'une seule entrée a un sous-menu');

		foreach($confirms as $id => $confirm) {

			$entry = $editor->querySelector('[data-menu="'.$id.'"] > .util-deck');

			$links = array_map(fn($link) => $link->getAttribute('href'), iterator_to_array($entry->querySelectorAll('.dropdown-item[target="_blank"]')));
			$deletes = array_map(fn($link) => [$link->getAttribute('post-id'), $link->getAttribute('data-confirm')], iterator_to_array($entry->querySelectorAll('[data-ajax="/website/menu:doDelete"]')));
			$parents = array_map(fn($link) => preg_replace('/^.*&parent=/', '', $link->getAttribute('href')), iterator_to_array($entry->querySelectorAll('a[href^="/website/menu:create"]')));

			$this->assertEquals($id === $ids['Boutique'] ? ['https://boutique.example.org/?a=1&b=2'] : [], $links, $confirm.' : le lien de l\'autre site');
			$this->assertEquals(array_fill(0, 3, [(string)$id, $confirm]), $deletes, $confirm.' : au bureau, dans le menu et sous le glissé');

			// Les deux questions que le script échange quand l'entrée gagne ou perd son sous-menu
			$label = $entry->parentElement->getAttribute('data-menu-name');
			$questions = array_map(fn($link) => [$link->getAttribute('data-menu-confirm-single'), $link->getAttribute('data-menu-confirm-parent')], iterator_to_array($entry->querySelectorAll('[data-ajax="/website/menu:doDelete"]')));
			$this->assertEquals(array_fill(0, 3, ['Retirer « '.$label.' » du menu ?', 'Retirer « '.$label.' » et son sous-menu ?']), $questions, $confirm.' : les deux questions du retrait');

			$this->assertEquals([(string)$id], array_values(array_unique($parents)), $confirm.' : les ajouts vont dans son sous-menu');

		}

	}

	/** Un ordre que le serveur accepte. */
	private function post(Website $eWebsite, array $positions): void {

		$thrown = $this->send($eWebsite, $positions);

		$this->assertEquals(\VoidAction::class, get_class($thrown), 'la route répond : '.$thrown->getMessage());

	}

	/** @param array<int, array{int, ?int}> $positions L'entrée et son parent, dans l'ordre de l'éditeur */
	private function send(Website $eWebsite, array $positions): \Throwable {

		return $this->replayPost('/website/menu:doUpdatePositions', [
			'structure' => $eWebsite['structure']['id'],
			'id' => $eWebsite['id'],
			'positions' => json_encode(array_map(fn(array $position) => ['id' => $position[0], 'parent' => $position[1]], $positions))
		]);

	}

	/** Les entrées de chaque niveau, par leur nom, telles que l'éditeur les relit. */
	private function getTree(Website $eWebsite): array {

		$tree = [];

		foreach(MenuLib::getByWebsite($eWebsite, onlyActive: FALSE) as $eMenu) {
			$tree[] = [$eMenu['label'], array_values($eMenu['cMenuChild']->getColumn('label'))];
		}

		return $tree;

	}

	/** Trois entrées seules dans le menu : un autre site, et deux textes sans lien. */
	private function createMenus(Website $eWebsite): array {

		// Le site naît avec ses entrées, que le test remplace par les siennes
		foreach(MenuLib::getByWebsite($eWebsite, onlyActive: FALSE) as $eMenu) {
			MenuLib::delete($eMenu);
		}

		return [
			'Boutique' => $this->createMenu($eWebsite, 'Boutique', 'https://boutique.example.org/?a=1&b=2'),
			'Horaires' => $this->createMenu($eWebsite, 'Horaires', NULL),
			'Contact' => $this->createMenu($eWebsite, 'Contact', NULL),
		];

	}

	private function createMenu(Website $eWebsite, string $label, ?string $url): int {

		$eMenu = new Menu(['website' => $eWebsite, 'structure' => $eWebsite['structure']]);

		$fw = new \FailWatch();

		$eMenu->build(MenuLib::getPropertiesCreate(), ['label' => $label, 'url' => $url, 'webpage' => NULL, 'parent' => NULL], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('entrée refusée : '.json_encode($fw->get())));

		MenuLib::create($eMenu);

		return $eMenu['id'];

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

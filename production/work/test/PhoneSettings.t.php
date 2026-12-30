<?php
namespace work;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les réglages de la production au téléphone : les interventions, leurs catégories et les fournisseurs. Un rang garde sa
 * donnée, et son menu porte chaque geste que le bureau met en boutons.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Les éléments sont
 * écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=work file=PhoneSettings
 */
class PhoneSettingsTest extends \Test {

	use \main\PhoneFixture;

	private \structure\Structure $eStructure;

	public function setUp(): void {

		$this->eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]);

		\structure\Structure::setConnected($this->eStructure);

	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	/** Une méthode dit son nom, plusieurs se comptent ; un compte nul ne s'écrit pas. */
	public function testAnActionReadsOnItsRow(): void {

		$this->assertEquals([
			'Désherbage Culture, Entretien des abords · 12 utilisations · 5 méthodes de travail',
			'Semis <b> Culture · 1 utilisation · En <ligne>',
			'Récolte Culture · 3 utilisations',
			'Réunion Entretien des abords',
		], $this->getRows($this->renderActions()), 'chaque intervention, ses catégories une fois, son compte et ses méthodes');

		$this->assertEquals(['Désherbage', 'Semis <b>', 'Récolte', 'Réunion'], $this->getMenuTitles($this->renderActions()), 'le menu porte le nom tel qu\'il est saisi');

		$served = $this->getServedDocument($this->renderActions());

		$this->assertEquals(['12', '1', '/', '/'], array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('td.text-end:not(.util-table-stack-action)')), $this->getRowsOf($served)), 'le bureau garde sa colonne des utilisations');

	}

	/** L'étoile pleine reste sur le rang d'un favori ; son geste, comme celui de l'étoile vide, est dans le menu. */
	public function testAFavoriteIsSeenAndChanged(): void {

		$rows = $this->getRowsOf($this->getPhoneDocument($this->renderActions()));

		$this->assertEquals([
			[FALSE, 'Ajouter aux favoris', '1'],
			[TRUE, 'Retirer des favoris', '0'],
			[FALSE, 'Ajouter aux favoris', '1'],
			[FALSE, 'Ajouter aux favoris', '1'],
		], array_map(function(\Dom\Element $row): array {

			$item = $row->querySelector('.dropdown-item[data-ajax="/work/action:doUpdateFavorite"]');

			return [$row->querySelector('[data-ajax="/work/action:doUpdateFavorite"]:not(.dropdown-item)') !== NULL, $this->getPhoneText($item), $item?->getAttribute('post-favorite')];

		}, $rows), 'l\'étoile montrée, l\'entrée du menu et ce qu\'elle enregistre');

	}

	/** Le compte menait aux interventions : le menu y mène, sauf quand le bureau n'a pas de lien. */
	public function testTheMenuLeadsToTheTasks(): void {

		$url = fn(int $id): string => '/series/analyze:tasks?id='.$this->eStructure['id'].'&action='.$id;

		$this->assertEquals([$url(1), $url(2), NULL, NULL], array_map(
			fn(\Dom\Element $row) => $row->querySelector('.dropdown-item[href^="/series/analyze:tasks"]')?->getAttribute('href'),
			$this->getRowsOf($this->getPhoneDocument($this->renderActions()))
		), 'les interventions de chaque ligne, sans lien quand elles ne se comptent pas');

	}

	/** Une méthode que le rang nomme ou compte garde ses deux gestes, et une intervention reçoit une méthode. */
	public function testEachMethodKeepsItsGestures(): void {

		$rows = $this->getRowsOf($this->getPhoneDocument($this->renderActions()));

		$methods = array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $group) => [
			$this->getPhoneText($group),
			$group->nextElementSibling->querySelector('[post-property="name"]')?->getAttribute('post-id'),
			$group->nextElementSibling->querySelector('[data-ajax="/work/method:doDelete"]')?->getAttribute('post-id'),
			$group->nextElementSibling->querySelector('[data-ajax="/work/method:doDelete"]')?->getAttribute('data-confirm'),
		], iterator_to_array($row->querySelectorAll('.dropdown-item-group'))), $rows);

		$confirm = 'Supprimer définitivement cette méthode ?';

		$this->assertEquals([
			[
				['À la houe', '11', '11', $confirm],
				['Au paillage', '12', '12', $confirm],
				['Au <gaz>', '13', '13', $confirm],
				['À la main', '14', '14', $confirm],
				['À la bineuse', '15', '15', $confirm],
			],
			[['En <ligne>', '21', '21', $confirm]],
			[],
			[],
		], $methods, 'chaque méthode se renomme et se supprime dans le menu de son intervention');

		$this->assertEquals([
			[0, 1], [0, 1], [0, 1], [0, 1],
		], array_map(fn(\Dom\Element $row) => [
			$row->querySelectorAll('[href^="/work/method:create"]:not(.dropdown-item, .util-list-swipe *)')->length,
			$row->querySelectorAll('.dropdown-item[href^="/work/method:create"]')->length,
		], $rows), 'aucun « + » sur le rang, l\'ajout est dans le menu');

	}

	/** Une intervention utilisée se désactive, une inutilisée se supprime, une protégée ne fait ni l'un ni l'autre. */
	public function testAProtectedActionCannotBeRemoved(): void {

		$this->assertEquals([
			['Désactiver l\'intervention 1 ?'],
			['Désactiver l\'intervention 2 ?'],
			[],
			['Supprimer l\'intervention 4 ?'],
		], array_map(
			fn(\Dom\Element $row) => array_values(array_filter($this->getItems($row), fn(string $item) => preg_match('/^(Supprimer|Désactiver|Réactiver) l\'intervention/u', $item) === 1)),
			$this->getRowsOf($this->getPhoneDocument($this->renderActions()))
		), 'la récolte, protégée, reste en place');

	}

	/** L'explication quitte l'écran, le lien vers les catégories reste. */
	public function testTheCategoriesStayWithinReach(): void {

		$html = $this->renderActions();
		$url = '/work/category:manage?structure='.$this->eStructure['id'];

		$phone = $this->getPhoneDocument($html);

		$this->assertEquals([0, 1], [$phone->querySelectorAll('.util-block-info')->length, $phone->querySelectorAll('[href="'.$url.'"]')->length], 'au téléphone, le lien sans l\'encart');

		$block = $this->getServedDocument($html)->querySelector('.util-block-info');

		$this->assertTrue(str_contains($this->getPhoneText($block), 'Les interventions sont classées en plusieurs catégories distinctes : Culture, Entretien des abords.'), 'le bureau garde le texte');
		$this->assertEquals($url, $block->querySelector('a.btn')?->getAttribute('href'), 'et le lien dans l\'encart');

	}

	/** Un geste impossible ne figure pas au menu : monter la première, descendre la dernière, supprimer la protégée. */
	public function testACategoryMenuOffersOnlyWhatItCanDo(): void {

		$html = new CategoryUi()->getManage($this->eStructure, new \Collection([
			new Category(['id' => 1, 'name' => 'Culture', 'fqn' => CATEGORIE_CULTURE, 'position' => 1]),
			new Category(['id' => 2, 'name' => 'Entretien <i>', 'fqn' => NULL, 'position' => 2]),
			new Category(['id' => 3, 'name' => 'Accueil', 'fqn' => NULL, 'position' => 3]),
		]));

		$this->assertEquals(['Culture', 'Entretien <i>', 'Accueil'], $this->getRows($html), 'le rang dit le nom, sa place se lit dans la liste');
		$this->assertEquals(['Culture', 'Entretien <i>', 'Accueil'], $this->getMenuTitles($html), 'le menu porte le même nom');

		$this->assertEquals([
			['Descendre 1 +1', 'Modifier la catégorie 1'],
			['Monter 2 -1', 'Descendre 2 +1', 'Modifier la catégorie 2', 'Supprimer la catégorie 2 ?'],
			['Monter 3 -1', 'Modifier la catégorie 3', 'Supprimer la catégorie 3 ?'],
		], array_map(fn(\Dom\Element $row) => $this->getItems($row), $this->getRowsOf($this->getPhoneDocument($html))), 'les gestes de chaque catégorie, sur elle-même');

	}

	public function testASupplierIsChangedFromItsMenu(): void {

		$html = new SupplierUi()->getManage($this->eStructure, new \Collection([
			new Supplier(['id' => 7, 'name' => 'Semences du Val', 'structure' => $this->eStructure]),
			new Supplier(['id' => 8, 'name' => 'Plants <u>', 'structure' => $this->eStructure]),
		]));

		$this->assertEquals(['Semences du Val', 'Plants <u>'], $this->getRows($html), 'le rang dit le nom');
		$this->assertEquals(['Semences du Val', 'Plants <u>'], $this->getMenuTitles($html), 'le menu porte le même nom');

		$this->assertEquals([
			['Modifier le fournisseur 7', 'Supprimer le fournisseur 7 ?'],
			['Modifier le fournisseur 8', 'Supprimer le fournisseur 8 ?'],
		], array_map(fn(\Dom\Element $row) => $this->getItems($row), $this->getRowsOf($this->getPhoneDocument($html))), 'les deux gestes de chaque fournisseur, sur lui-même');

	}

	/** Les entrées d'un menu, l'élément qu'elles visent, le sens d'un déplacement et « ? » quand une confirmation précède. */
	private function getItems(\Dom\Element $row): array {

		return array_map(function(\Dom\Element $item): string {

			parse_str(parse_url($item->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);

			$text = $this->getPhoneText($item).' '.($item->getAttribute('post-id') ?? $query['id'] ?? '');

			if($item->hasAttribute('post-increment')) {
				$text .= ' '.sprintf('%+d', $item->getAttribute('post-increment'));
			}

			return $text.($item->hasAttribute('data-confirm') ? ' ?' : '');

		}, iterator_to_array($row->querySelectorAll('.util-table-row-menu + .dropdown-list .dropdown-item')));

	}

	/** Le texte de chaque rang, sans son menu ni son glissé, que le téléphone ne montre qu'au geste. */
	private function getRows(string $html): array {

		$document = $this->getPhoneDocument($html);

		foreach($document->querySelectorAll('.dropdown-list, .util-list-swipe') as $node) {
			$node->remove();
		}

		return array_map(fn(\Dom\Element $row) => implode(' ', array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->children)), fn(string $text) => $text !== '')), $this->getRowsOf($document));

	}

	/** Le nom que chaque menu répète au-dessus de ses entrées. */
	private function getMenuTitles(string $html): array {
		return array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.util-table-row-menu + .dropdown-list .dropdown-title')), $this->getRowsOf($this->getPhoneDocument($html)));
	}

	private function getRowsOf(\Dom\HTMLDocument $document): array {
		return iterator_to_array($document->querySelectorAll('tbody > tr'));
	}

	private function renderActions(): string {

		$method = fn(int $id, string $name) => new Method(['id' => $id, 'name' => $name]);

		$action = fn(int $id, string $name, array $categories, ?int $tasks, ?int $flows, bool $favorite, array $methods, ?string $fqn = NULL) => new Action([
			'id' => $id,
			'name' => $name,
			'fqn' => $fqn,
			'color' => '#aa0000',
			'categories' => $categories,
			'tasks' => $tasks,
			'flows' => $flows,
			'favorite' => $favorite,
			'status' => Action::ACTIVE,
			'cMethod' => new \Collection($methods),
		]);

		$cAction = new \Collection([
			$action(1, 'Désherbage', [1, 2], 10, 2, FALSE, [$method(11, 'À la houe'), $method(12, 'Au paillage'), $method(13, 'Au <gaz>'), $method(14, 'À la main'), $method(15, 'À la bineuse')]),
			$action(2, 'Semis <b>', [1], 1, NULL, TRUE, [$method(21, 'En <ligne>')]),
			$action(3, 'Récolte', [1], NULL, 3, FALSE, [], ACTION_RECOLTE),
			$action(4, 'Réunion', [2], NULL, NULL, FALSE, []),
		]);

		$cCategory = new \Collection([
			1 => new Category(['id' => 1, 'name' => 'Culture']),
			2 => new Category(['id' => 2, 'name' => 'Entretien des abords']),
		]);

		return new ActionUi()->getManage($this->eStructure, [Action::ACTIVE => 4, Action::INACTIVE => 0], $cAction, $cCategory, new \Search(['status' => Action::ACTIVE]));

	}

}
?>

<?php
namespace product;

require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les réglages des produits au téléphone : les catégories, rangées à la main, et les unités de vente, où celles qui sont
 * fournies avec le logiciel se distinguent de celles de la structure. Un rang garde sa donnée, et son menu porte chaque
 * geste que le bureau met en boutons.
 *
 * Un cas ne lit que ce qu'une largeur montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Les éléments et le
 * membre sont écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=product file=PhoneSettings
 */
class PhoneSettingsTest extends \Test {

	use \main\ListSwipeFixture;
	use \main\PhoneFixture;

	private \structure\Structure $eStructure;
	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;

	public function setUp(): void {

		$this->eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]);
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		\structure\Structure::setConnected($this->eStructure);

		$this->connectAs(admin: TRUE);

	}

	// Les caches sont des propriétés de processus : un membre inventé suivrait les méthodes et les fichiers suivants
	public function tearDown(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::resetConnected();

	}

	/** Le menu d'une catégorie porte chaque geste du bureau, sans celui qui est impossible : monter la première, descendre la dernière. */
	public function testACategoryMenuOffersOnlyWhatItCanDo(): void {

		$html = $this->renderCategories(['Légumes', 'Fruits <i>', 'Œufs']);
		$rows = $this->getPhoneRows($html);

		$this->assertEquals([['Légumes'], ['Fruits <i>'], ['Œufs']], array_map($this->readRow(...), $rows), 'le rang dit le nom, sa place se lit dans la liste');
		$this->assertEquals(['Légumes', 'Fruits <i>', 'Œufs'], array_map($this->getMenuTitle(...), $rows), 'le menu porte le nom de sa catégorie');

		$this->assertEquals([
			['Descendre 1 +1', 'Modifier la catégorie 1', 'Supprimer la catégorie 1 ?'],
			['Monter 2 -1', 'Descendre 2 +1', 'Modifier la catégorie 2', 'Supprimer la catégorie 2 ?'],
			['Monter 3 -1', 'Modifier la catégorie 3', 'Supprimer la catégorie 3 ?'],
		], array_map($this->getItems(...), $rows), 'les gestes de chaque catégorie, sur elle-même');

		foreach($rows as $index => $row) {
			$this->assertSwipe(['Modifier' => '/product/category:update?id='.($index + 1)], $row, 'la catégorie '.($index + 1));
		}

	}

	/** Seule, une catégorie n'a pas de place à changer. */
	public function testASingleCategoryDoesNotMove(): void {

		$rows = $this->getPhoneRows($this->renderCategories(['Légumes']));

		$this->assertEquals([['Modifier la catégorie 1', 'Supprimer la catégorie 1 ?']], array_map($this->getItems(...), $rows), 'ni monter ni descendre');

	}

	/** L'écran s'ouvre à qui vend, la catégorie ne se modifie qu'avec les droits d'administration. */
	public function testWithoutTheRightNoGestureIsOffered(): void {

		$this->connectAs(admin: FALSE);

		$rows = $this->getPhoneRows($this->renderCategories(['Légumes', 'Fruits']));

		$this->assertEquals([['Légumes'], ['Fruits']], array_map($this->readRow(...), $rows), 'la liste se lit');
		$this->assertEquals([0, 0], array_map(fn(\Dom\Element $row) => $row->querySelectorAll('a, button')->length, $rows), 'aucun geste sur un rang');

	}

	/** L'icône choisie reste sur le rang de sa catégorie. */
	public function testACategoryKeepsItsIcon(): void {

		$rows = $this->getPhoneRows($this->renderCategories(['Légumes', 'Divers', 'Œufs'], ['legume', NULL, 'oeuf']));

		$this->assertEquals([['legume'], [], ['oeuf']], array_map($this->getIcons(...), $rows), 'l\'icône de chaque catégorie');

	}

	/** Le bureau garde le numéro, les deux flèches, la roue et la corbeille de chaque ligne. */
	public function testTheDesktopKeepsTheGesturesOfACategory(): void {

		$rows = $this->getRows($this->getDesktopDocument($this->renderCategories(['Légumes', 'Fruits', 'Œufs'])));

		$this->assertEquals([['1.', 'Légumes'], ['2.', 'Fruits'], ['3.', 'Œufs']], array_map($this->readRow(...), $rows), 'le numéro et le nom');

		$this->assertEquals([
			['/product/category:doIncrementPosition 1 +1', '/product/category:update 1', '/product/category:doDelete 1 ?'],
			['/product/category:doIncrementPosition 2 -1', '/product/category:doIncrementPosition 2 +1', '/product/category:update 2', '/product/category:doDelete 2 ?'],
			['/product/category:doIncrementPosition 3 -1', '/product/category:update 3', '/product/category:doDelete 3 ?'],
		], array_map($this->getButtons(...), $rows), 'les boutons de chaque ligne');

	}

	/** Un intertitre dit une fois d'où viennent les unités, et chaque rang tient les trois noms de la sienne, dans l'ordre du bureau. */
	public function testTheOriginOfAUnitIsSaidOnce(): void {

		$phone = $this->getPhoneDocument($this->renderUnits());

		$this->assertEquals(['Singulier', 'Pluriel', 'Abréviation'], $this->getPhoneHead($phone), 'la tête nomme les trois colonnes');

		$this->assertEquals([
			['Fournies par défaut 2'],
			['botte', 'bottes', 'bte'],
			['kg', 'kg', 'kg'],
			['Personnalisées 2'],
			['bourriche <b>', 'bourriches <b>', 'bour.'],
			['plateau', 'plateaux', 'plat.'],
		], array_map($this->readRow(...), $this->getRows($phone)), 'les unités fournies sous leur titre, puis celles de la structure');

		$this->assertEquals([
			['botte', 'bottes', 'bte', 'Fournie par défaut'],
			['kg', 'kg', 'kg', 'Fournie par défaut'],
			['bourriche <b>', 'bourriches <b>', 'bour.', 'Personnalisée'],
			['plateau', 'plateaux', 'plat.', 'Personnalisée'],
		], array_map($this->readRow(...), $this->getRows($this->getDesktopDocument($this->renderUnits()))), 'le bureau garde sa colonne et aucun titre');

	}

	/** Un groupe sans unité n'a pas de titre. */
	public function testAnEmptyGroupHasNoTitle(): void {

		$titles = fn(array $ids) => array_map($this->getPhoneText(...), iterator_to_array($this->getPhoneDocument($this->renderUnits($ids))->querySelectorAll('.tr-title')));

		$this->assertEquals(['Fournies par défaut 2'], $titles([1, 2]), 'une structure sans unité à elle');
		$this->assertEquals(['Personnalisées 1'], $titles([3]), 'une structure sans unité fournie');

	}

	/** Une unité de la structure se modifie et se supprime, une unité fournie n'ouvre rien. */
	public function testOnlyAUnitOfTheStructureOpensAMenu(): void {

		$rows = array_values(array_filter($this->getPhoneRows($this->renderUnits()), fn(\Dom\Element $row) => $row->classList->contains('tr-title') === FALSE));

		$this->assertEquals([
			[],
			[],
			['Modifier l\'unité 3', 'Supprimer l\'unité 3 ?'],
			['Modifier l\'unité 4', 'Supprimer l\'unité 4 ?'],
		], array_map($this->getItems(...), $rows), 'les gestes de chaque unité, sur elle-même');

		$this->assertEquals(['', '', 'bourriche <b>', 'plateau'], array_map($this->getMenuTitle(...), $rows), 'le menu porte le nom de son unité');
		$this->assertEquals([0, 0], array_map(fn(\Dom\Element $row) => $row->querySelectorAll('a, button, [onclick]')->length, array_slice($rows, 0, 2)), 'aucun geste sur une unité fournie');

		$this->assertSwipe([], $rows[0], 'une unité fournie');
		$this->assertSwipe(['Modifier' => '/product/unit:update?id=3'], $rows[2], 'une unité de la structure');

	}

	/** Le bureau garde la saisie sur place des trois noms, la roue et la corbeille d'une unité de la structure. */
	public function testTheDesktopKeepsTheGesturesOfAUnit(): void {

		$rows = $this->getRows($this->getDesktopDocument($this->renderUnits()));

		$this->assertEquals([[], [], ['singular', 'plural', 'short'], ['singular', 'plural', 'short']], array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $field) => $field->getAttribute('post-property'), iterator_to_array($row->querySelectorAll('[onclick^="Lime.Quick.start"]'))),
			$rows
		), 'les champs qui se corrigent sur place');

		$this->assertEquals([
			[], [],
			['/product/unit:update 3', '/product/unit:doDelete 3 ?'],
			['/product/unit:update 4', '/product/unit:doDelete 4 ?'],
		], array_map($this->getButtons(...), $rows), 'les boutons de chaque ligne');

	}

	private function renderCategories(array $names, array $icons = []): string {

		$cCategory = new \Collection();

		foreach($names as $index => $name) {
			$cCategory[$index + 1] = new Category([
				'id' => $index + 1,
				'name' => $name,
				'icon' => $icons[$index] ?? NULL,
				'position' => $index + 1,
				'structure' => $this->eStructure,
			]);
		}

		return new CategoryUi()->getManage($this->eStructure, $cCategory);

	}

	/** Deux unités fournies puis deux de la structure, dans l'ordre où la page les lit ; `$ids` n'en garde qu'une partie. */
	private function renderUnits(array $ids = [1, 2, 3, 4]): string {

		$cUnit = new \Collection();

		foreach([
			1 => ['botte', 'bottes', 'bte', 'bunch'],
			2 => ['kg', 'kg', 'kg', 'kg'],
			3 => ['bourriche <b>', 'bourriches <b>', 'bour.', NULL],
			4 => ['plateau', 'plateaux', 'plat.', NULL],
		] as $id => [$singular, $plural, $short, $fqn]) {

			if(in_array($id, $ids)) {
				$cUnit[$id] = new Unit(['id' => $id, 'singular' => $singular, 'plural' => $plural, 'short' => $short, 'fqn' => $fqn, 'structure' => $this->eStructure]);
			}

		}

		return new UnitUi()->getManage($cUnit);

	}

	/** Les rangs du téléphone, chacun avec son menu et son glissé. */
	private function getPhoneRows(string $html): array {
		return $this->getRows($this->getPhoneDocument($html));
	}

	private function getRows(\Dom\HTMLDocument $document): array {
		return iterator_to_array($document->querySelectorAll('tbody > tr'));
	}

	/** Le texte de chaque cellule d'un rang, sans son menu ni son glissé, que le téléphone ne montre qu'au geste. */
	private function readRow(\Dom\Element $row): array {

		$row = $row->cloneNode(TRUE);

		foreach(iterator_to_array($row->querySelectorAll('.dropdown-list, .util-list-swipe')) as $node) {
			$node->remove();
		}

		return array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->children)), fn(string $text) => $text !== ''));

	}

	/** Les icônes de catégorie d'un rang, par leur nom ; celles de ses gestes viennent d'un autre fichier. */
	private function getIcons(\Dom\Element $row): array {

		$addresses = array_map(fn(\Dom\Element $use) => $use->getAttribute('xlink:href'), iterator_to_array($row->querySelectorAll('use')));

		return array_map(fn(string $address) => parse_url($address, PHP_URL_FRAGMENT), array_values(array_filter($addresses, fn(string $address) => str_contains($address, '/categories.svg'))));

	}

	/** Les entrées du menu d'un rang, l'élément qu'elles visent, le sens d'un déplacement et « ? » quand une confirmation précède. */
	private function getItems(\Dom\Element $row): array {
		return array_map(fn(\Dom\Element $item) => $this->readGesture($item, $this->getPhoneText($item)), iterator_to_array($row->querySelectorAll('.util-table-row-menu + .dropdown-list .dropdown-item')));
	}

	/** Les boutons d'une ligne du bureau, par leur adresse ; un bouton éteint n'en a pas. */
	private function getButtons(\Dom\Element $row): array {
		return array_map(fn(\Dom\Element $button) => $this->readGesture($button, $button->getAttribute('data-ajax') ?? strtok($button->getAttribute('href'), '?')), iterator_to_array($row->querySelectorAll('a.btn:is([href], [data-ajax])')));
	}

	private function readGesture(\Dom\Element $gesture, string $label): string {

		parse_str(parse_url($gesture->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);

		$text = $label.' '.($gesture->getAttribute('post-id') ?? $query['id'] ?? '');

		if($gesture->hasAttribute('post-increment')) {
			$text .= ' '.sprintf('%+d', $gesture->getAttribute('post-increment'));
		}

		return $text.($gesture->hasAttribute('data-confirm') ? ' ?' : '');

	}

	/** Le nom que le menu répète au-dessus de ses entrées ; vide pour un rang sans menu. */
	private function getMenuTitle(\Dom\Element $row): string {
		return $this->getPhoneText($row->querySelector('.util-table-row-menu + .dropdown-list .dropdown-title'));
	}

	private function connectAs(bool $admin): void {

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		self::getMemberCache()->setValue(NULL, [$eUser['id'] => new \Collection([
			\structure\FixtureLib::F1 => new \structure\Member([
				'structure' => \structure\FixtureLib::F1,
				'role' => new \structure\Role(['admin' => $admin, 'selling' => TRUE]),
			]),
		])] + $this->cMemberOnlineInitial);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>

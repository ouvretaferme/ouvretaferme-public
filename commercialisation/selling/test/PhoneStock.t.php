<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La liste des stocks au téléphone : un rang par produit, son stock entre un moins et un plus, et ce qui distingue deux
 * produits de même nom.
 *
 * Les cas lisent la page rejouée telle que le téléphone la montre (`PhoneFixture`), les règles que `stock.css` y ajoute
 * comprises. Le rendu, et le rang que son stock ouvre, se jugent dans Chrome. Le panneau du stock est dans
 * `product/StockUpdatePage`.
 *
 * Lancement : dev/test package=selling file=PhoneStock
 */
class PhoneStockTest extends \catalog\CatalogFixtureTest {

	use \main\ListSwipeFixture;
	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new \product\ProductModel();
	}

	public function setUp(): void {
		parent::setUp();
		$this->setAdminOnline();
	}

	/** Chaque geste d'un rang agit sur son produit sous le nom de ce qu'il fait, et un stock à zéro ne propose plus de diminuer. */
	public function testEachRowMovesItsOwnStock(): void {

		$eProductFull = $this->createStocked('Courge pleine', 1157.75);
		$eProductEmpty = $this->createStocked('Courge finie', 0.0);
		$eProductUnlimited = $this->createStocked('Courge illimitée', NULL);

		$document = $this->openStocks();

		foreach([
			[$eProductFull, '1 158', ['decrement', 'update', 'increment'], ['Diminuer' => 'decrement', 'Augmenter' => 'increment']],
			[$eProductEmpty, '0', ['update', 'increment'], ['Augmenter' => 'increment']],
			[$eProductUnlimited, 'Illimité', ['update'], []],
		] as [$eProduct, $value, $names, $spoken]) {

			$row = $this->getRow($document, $eProduct);
			$hrefs = array_map(fn($link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a[href^="/product/stock:"]')));

			$this->assertEquals(array_map(fn($name) => '/product/stock:'.$name.'?id='.$eProduct['id'], $names), $hrefs, $eProduct['name'].' : ses gestes');
			$this->assertEquals($value, $this->getPhoneText($row->querySelector('a[href="/product/stock:update?id='.$eProduct['id'].'"]')), $eProduct['name'].' : ce que montre le lien qui corrige le stock');

			// Le moins et le plus n'ont que leur icône : un lecteur d'écran ne les distingue que par ce nom
			$read = [];

			foreach($row->querySelectorAll('.util-plus-minus-button') as $button) {
				$read[trim($button->textContent)] = $button->getAttribute('href');
			}

			$this->assertEquals(array_map(fn($name) => '/product/stock:'.$name.'?id='.$eProduct['id'], $spoken), $read, $eProduct['name'].' : le nom du moins et du plus');

		}

	}

	/** L'unité a perdu sa colonne : sans elle, 12 kg et 12 pièces se lisent pareil. */
	public function testTheUnitFollowsTheStock(): void {

		$eProductKg = $this->createStocked('Radis', 12.0);
		$eProductPiece = $this->createStocked('Salade', 12.0, ['unit' => $this->getUnitPiece()]);

		$this->assertEquals(['kg', 'p.'], $this->readUnits([$eProductKg, $eProductPiece]));

	}

	/** Deux produits de même nom au stock illimité ne se séparent que par leur unité, qu'aucun nombre n'appelle. */
	public function testTheUnitFollowsAnUnlimitedStock(): void {

		$eProductKg = $this->createStocked('Chou chinois', NULL);
		$eProductPiece = $this->createStocked('Chou chinois', NULL, ['unit' => $this->getUnitPiece()]);

		$this->assertEquals(['kg', 'p.'], $this->readUnits([$eProductKg, $eProductPiece]));

	}

	/** Les gestes du menu, que le téléphone retire du rang, restent au glissé, sur le bon produit. */
	public function testTheMenuOfARowIsReachedBySwiping(): void {

		$eProduct = $this->createStocked('Carotte', 5.0);
		$eProductHarvested = $this->createStocked('Betterave', 5.0);

		// Sans la tâche de récolte dont le produit la tire : seul compte ici qu'une récolte attende
		$eStockBookmark = new \product\StockBookmark([
			'structure' => $this->eStructure,
			'product' => $eProductHarvested,
			'plant' => $this->getPlant(),
			'unit' => \product\StockBookmark::KG,
		]);

		\product\StockBookmark::model()->insert($eStockBookmark);

		$document = $this->getServedDocument($this->render());

		$this->assertSwipe(['Désactiver le suivi' => '/product/stock:doDisableStock'], $this->getRow($document, $eProduct), 'sans récolte');
		$this->assertSwipe(['Récoltes' => '/product/stock:bookmarks?id='.$eProductHarvested['id'], 'Désactiver le suivi' => '/product/stock:doDisableStock'], $this->getRow($document, $eProductHarvested), 'avec une récolte');

		$this->assertEquals(
			[(string)$eProduct['id'], (string)$eProductHarvested['id']],
			array_map(fn($eProduct) => $this->getRow($document, $eProduct)->querySelector('.util-list-swipe-action[data-ajax]')->getAttribute('post-id'), [$eProduct, $eProductHarvested]),
			'chacun arrête le suivi de son produit'
		);

	}

	/** Deux produits que leur nom et leur unité ne séparent pas gardent leur référence ; les autres ne disent que leur nom. */
	public function testOnlyHomonymsKeepWhatTellsThemApart(): void {

		$properties = ['reference' => 'REF-A', 'additional' => 'Calibre 40'];

		$eProductFirst = $this->createStocked('Tomate ancienne', 5.0, $properties);
		$eProductSecond = $this->createStocked('tomate ancienne', 5.0, ['reference' => 'REF-B'] + $properties);
		$eProductUnit = $this->createStocked('Tomate ancienne', 5.0, ['reference' => 'REF-C', 'unit' => $this->getUnitPiece()] + $properties);
		$eProductAlone = $this->createStocked('Aubergine', 5.0, ['reference' => 'REF-D'] + $properties);

		$document = $this->openStocks();

		$seen = [];

		foreach([$eProductFirst, $eProductSecond, $eProductUnit, $eProductAlone] as $eProduct) {

			$text = $this->getPhoneText($this->getRow($document, $eProduct));

			$seen[] = [str_contains($text, $eProduct['reference']), str_contains($text, $eProduct['additional'])];

		}

		$this->assertEquals([[TRUE, TRUE], [TRUE, TRUE], [FALSE, FALSE], [FALSE, FALSE]], $seen, 'la référence et le complément de chaque rang');

	}

	/** Deux sœurs de même nom gardent leur référence ; la même variante dans une autre famille se lit déjà sous le nom de la sienne. */
	public function testHomonymsOfAFamilyAreItsSisters(): void {

		$products = [];

		foreach(['Miel de printemps' => ['REF-A', 'REF-B'], 'Miel de forêt' => ['REF-C']] as $family => $references) {

			$eProductPrincipal = new \product\Product();

			foreach($references as $reference) {

				$eProduct = $this->createProduct('Pot de 500 g', ['reference' => $reference, 'variantOf' => $eProductPrincipal]);

				if($eProductPrincipal->empty()) {
					$eProductPrincipal = \product\VariantLib::enable($eProduct, \product\Product::VARIANT, $family);
				}

				\product\StockLib::enable(\product\ProductLib::getById($eProduct['id']));
				$products[$reference] = $eProduct;

			}

		}

		$document = $this->openStocks();

		$seen = [];

		foreach($products as $reference => $eProduct) {
			$seen[$reference] = str_contains($this->getPhoneText($this->getRow($document, $eProduct)), $reference);
		}

		$this->assertEquals(['REF-A' => TRUE, 'REF-B' => TRUE, 'REF-C' => FALSE], $seen, 'la référence de chaque variante');

	}

	/** Deux familles de même nom gardent leur complément, que leurs variantes ne redisent pas ; une famille seule ne dit que son nom. */
	public function testFamiliesOfTheSameNameKeepWhatTellsThemApart(): void {

		$families = [['Potimarron', 'Lot du hangar'], ['potimarron', 'Lot de la cave'], ['Butternut', 'Lot de la grange']];

		// Le rang d'une tête ne montre pas d'unité : une famille à la pièce se confond avec sa jumelle au kilo
		$units = ['potimarron' => ['unit' => $this->getUnitPiece()]];

		foreach($families as [$family, $additional]) {

			// Sans stock suivi, le produit qui donne son complément à la tête n'a pas de rang : le complément lu est celui de la tête
			$eProductPrincipal = \product\VariantLib::enable($this->createProduct($family, ['additional' => $additional] + ($units[$family] ?? [])), \product\Product::VARIANT, $family);

			$this->createStocked('Calibre moyen', 5.0, ['additional' => 'Trié', 'variantOf' => $eProductPrincipal]);

		}

		$text = $this->getPhoneText($this->openStocks()->querySelector('body'));

		$this->assertEquals([3, [TRUE, TRUE, FALSE], FALSE], [
			substr_count($text, 'Calibre moyen'),
			array_map(fn($family) => str_contains($text, $family[1]), $families),
			str_contains($text, 'Trié'),
		], 'les variantes, le complément de chaque famille, puis celui des variantes');

	}

	/** L'achat-revente se lit sur le produit que lui seul sépare d'un autre, et non sur un produit que son nom désigne déjà. */
	public function testResaleTellsHomonymsApart(): void {

		$products = [];

		foreach([['Ail sec', \product\Product::PRODUCTION], ['Ail sec', \product\Product::RESALE], ['Échalote', \product\Product::RESALE]] as [$name, $distribution]) {
			$products[] = $this->createStocked($name, 5.0, ['distribution' => $distribution]);
		}

		$document = $this->openStocks();

		$this->assertEquals([FALSE, TRUE, FALSE], array_map(
			fn($eProduct) => str_contains($this->getPhoneText($this->getRow($document, $eProduct)), 'Achat-revente'),
			$products
		));

	}

	/** Trier par date sans la montrer rangerait les produits dans un ordre que rien n'explique. */
	public function testTheDateShowsWhenItSortsTheList(): void {

		$this->setClock('2026-06-10 12:00:00');

		$eProductOld = $this->createStocked('Ail', 5.0);
		$this->setUpdated($eProductOld, '2026-06-08 09:15:00');

		$eProductRecent = $this->createStocked('Basilic', 5.0);
		$this->setUpdated($eProductRecent, '2026-06-09 10:30:00');

		foreach([
			'' => [FALSE, FALSE],
			'stockUpdatedAt-' => [TRUE, TRUE],
			'stockUpdatedAt' => [TRUE, TRUE],
			'name' => [FALSE, FALSE],
		] as $sort => $expected) {

			$document = $this->openStocks($sort);

			$seen = [];

			foreach([[$eProductOld, '09:15'], [$eProductRecent, '10:30']] as [$eProduct, $hour]) {
				$seen[] = str_contains($this->getPhoneText($this->getRow($document, $eProduct)), $hour);
			}

			$this->assertEquals($expected, $seen, 'triée par « '.$sort.' »');

			// La roue propose ce tri tant que la tête de la liste ne le porte pas, et l'un des deux seulement
			$this->assertEquals([in_array(TRUE, $expected), in_array(TRUE, $expected) === FALSE], [
				$document->querySelector('thead a[href*="sort=stockUpdatedAt"]') !== NULL,
				$document->querySelector('a.dropdown-item[href*="sort=stockUpdatedAt-"]') !== NULL,
			], 'triée par « '.$sort.' » : le tri dans la tête, puis dans la roue');

		}

	}

	private function createStocked(string $name, ?float $stock, array $properties = []): \product\Product {

		$eProduct = $this->createProduct($name, $properties);

		\product\StockLib::enable($eProduct);

		if($stock !== NULL) {
			\product\StockLib::set($eProduct, $stock);
		}

		return \product\ProductLib::getById($eProduct['id']);

	}

	/** L'unité que le téléphone écrit derrière le stock de chaque produit. */
	private function readUnits(array $products): array {

		$document = $this->openStocks();

		return array_map(
			fn($eProduct) => $this->getRow($document, $eProduct)->querySelector('a[href="/product/stock:update?id='.$eProduct['id'].'"] [data-unit]')?->getAttribute('data-unit'),
			$products
		);

	}

	private function setUpdated(\product\Product $eProduct, string $date): void {

		// Sans build() ni Lib : la date d'un mouvement est celle de son écriture, que le produit ne laisse pas choisir
		$this->assertEquals(1, \product\Stock::model()->update($eProduct['stockLast'], ['createdAt' => $date]), 'le mouvement est daté');
		$this->assertEquals(1, \product\Product::model()->update($eProduct, ['stockUpdatedAt' => $date]), 'le stock est daté');

	}

	private function render(string $sort = ''): string {

		$thrown = $this->replayPage('selling/index', '/ferme/{id}/stocks', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), ['id' => (string)$this->eStructure['id']] + ($sort === '' ? [] : ['sort' => $sort]));

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('La page des stocks ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return $this->renderReplayed($thrown, 'selling/index', '/ferme/{id}/stocks', title: TRUE);

	}

	/** La page au téléphone, sans ce que la feuille des stocks y cache de plus que le socle. */
	private function openStocks(string $sort = ''): \Dom\HTMLDocument {

		$document = $this->getPhoneDocument($this->render($sort));
		$hidden = 0;

		foreach(\dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/base/product/static/css/stock.css')) as $rule) {

			if($rule['property'] !== 'display' or $rule['value'] !== 'none' or $rule['media'] !== '@media not all and (min-width: 768px)') {
				continue;
			}

			$hidden++;

			foreach($document->querySelectorAll($rule['selector']) as $node) {
				$node->remove();
			}

		}

		$this->assertTrue($hidden > 0, 'la feuille des stocks se lit');

		return $document;

	}

	private function getRow(\Dom\HTMLDocument $document, \product\Product $eProduct): \Dom\Element {

		$link = $document->querySelector('.stock-item-table a[href="/product/stock:update?id='.$eProduct['id'].'"]');

		if($link === NULL) {
			throw new \Exception($eProduct['name'].' n\'a pas de rang');
		}

		return $link->closest('tr');

	}

}
?>

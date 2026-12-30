<?php
namespace selling;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les articles d'une commande lue par son client, au téléphone : un article par rang, son nom et son montant, puis sa
 * quantité, son prix, son colisage, son taux de TVA et sa conversion au bio. Ce que tous partagent se lit une fois, en tête.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), et un dernier lit le bureau, où aucune cellule ne change.
 * Le rendu se juge dans Chrome. La vente et ses articles sont écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=selling file=PhoneOrder
 */
class PhoneOrderTest extends \Test {

	use \main\PhoneFixture;

	/** Une AMAP du décor, citée par les adresses attendues et jamais lue. */
	private const int AMAP = \structure\FixtureLib::A1;

	/**
	 * Un article au poids, un en colis à prix remisé et un d'un producteur qui abrège lui-même son unité en « u. » : une
	 * valeur prise au voisin, un colis compté pour une pièce ou une unité tue à tort se lit dans la différence.
	 */
	public function testEachArticleKeepsItsValues(): void {

		$document = $this->getPhoneDocument($this->getOrder($this->getSalePro(), $this->getItemsPro()));

		$this->assertEquals([
			['Carottes <b>', '6,75 €', '1,5 kg × 4,50 € / kg · TVA 5,5 %', TRUE],
			['Poulet prêt à cuire', '150,00 €', '12 × 14,00 €12,50 € · colis de 6 · TVA 5,5 %', FALSE],
			['Terrine aux figues', '11,80 €', '2 u. × 5,90 € / u. · TVA 20 %', FALSE],
		], $this->getArticles($document), 'le nom, le montant, puis la quantité, le prix, le colis et le taux de chacun, et le logo de l\'article bio');

		$this->assertEquals('14,00 €', $this->getPhoneText($document->querySelector('.util-strikethrough')), 'des deux prix, l\'ancien est barré');
		$this->assertEquals([['Total', '168,55 €']], $this->getTotals($document));

	}

	/** La tête dit ce que valent tous les montants : un taux qu'elle tait doit se lire sur chaque rang, et l'inverse. */
	public function testTheHeadSaysWhatEveryAmountShares(): void {

		$getHead = fn(Sale $eSale, \Collection $cItem) => $this->getPhoneHead($this->getPhoneDocument($this->getOrder($eSale, $cItem)));
		$getDetails = fn(Sale $eSale, \Collection $cItem) => array_column($this->getArticles($this->getPhoneDocument($this->getOrder($eSale, $cItem))), 2);

		$this->assertEquals(['Montant HT'], $getHead($this->getSalePro(), $this->getItemsPro()), 'deux taux : chaque article porte le sien');

		$cItem = $this->getItemsPro(vatRate: 5.5);

		$this->assertEquals(['Montant HT', 'TVA 5,5 %'], $getHead($this->getSalePro(), $cItem), 'un taux commun se lit en tête');
		$this->assertEquals([
			'1,5 kg × 4,50 € / kg',
			'12 × 14,00 €12,50 € · colis de 6',
			'2 u. × 5,90 € / u.',
		], $getDetails($this->getSalePro(), $cItem), 'et ne se répète sur aucun article');

		$this->assertEquals(['Montant TTC', 'TVA 5,5 %'], $getHead($this->getSalePro(['taxes' => Sale::INCLUDING]), $cItem), 'une vente toutes taxes comprises le dit');

		foreach([
			'un particulier' => ['type' => Customer::PRIVATE, 'taxes' => Sale::INCLUDING],
			'un producteur sans TVA' => ['hasVat' => FALSE],
		] as $case => $properties) {
			$this->assertEquals([], $getHead($this->getSalePro($properties), $this->getItemsPro()), $case.' : aucune tête, comme au bureau ni TVA ni HT');
			$this->assertEquals([
				'1,5 kg × 4,50 € / kg',
				'12 × 14,00 €12,50 € · colis de 6',
				'2 u. × 5,90 € / u.',
			], $getDetails($this->getSalePro($properties), $this->getItemsPro()), $case.' : aucun taux sur les articles');
		}

	}

	/** Une tête qui n'a ni taux ni montant à nommer ne se pose pas : une bande vide couvrirait la liste. */
	public function testTheHeadNamesOnlyWhatItCanSay(): void {

		$getHead = fn(Sale $eSale, \Collection $cItem) => $this->getPhoneHead($this->getPhoneDocument($this->getOrder($eSale, $cItem)));

		$document = $this->getPhoneDocument($this->getOrder($this->getSalePro(['price' => NULL, 'priceInitial' => NULL]), new \Collection()));

		$this->assertEquals(['Montant HT'], $this->getPhoneHead($document), 'une commande sans article n\'a pas de taux à dire');
		$this->assertEquals([['Total', '0,00 €']], $this->getTotals($document));

		$eSale = $this->getSalePro(['profile' => Sale::PASS]);

		$this->assertEquals([], $getHead($eSale, $this->getItemsPro()), 'une livraison d\'abonnement à deux taux n\'a ni montant ni taux commun');
		$this->assertTrue($this->getPhoneDocument($this->getOrder($eSale, $this->getItemsPro()))->querySelector('.util-table-stack-headed') === NULL, 'et aucune bande ne reste à sa place');

	}

	/** La livraison a son propre taux : tu, il laisserait croire que la tête vaut pour elle. */
	public function testShippingKeepsItsOwnVatRate(): void {

		$getOrder = function(float $vatRate): \Dom\HTMLDocument {

			$cItem = $this->getItemsPro(vatRate: 5.5);
			$cItem[] = $this->getShipping($vatRate);

			return $this->getPhoneDocument($this->getOrder($this->getSalePro(), $cItem));

		};

		$document = $getOrder(20.0);

		$this->assertEquals(['Montant HT'], $this->getPhoneHead($document), 'la livraison seule diffère : la tête n\'annonce plus de taux');
		$this->assertEquals([
			'1,5 kg × 4,50 € / kg · TVA 5,5 %',
			'12 × 14,00 €12,50 € · colis de 6 · TVA 5,5 %',
			'2 u. × 5,90 € / u. · TVA 5,5 %',
			'TVA 20 %',
		], array_column($this->getArticles($document), 2), 'chaque rang porte son taux, la livraison comprise');

		$document = $getOrder(5.5);

		$this->assertEquals(['Montant HT', 'TVA 5,5 %'], $this->getPhoneHead($document), 'au même taux, il se lit en tête');
		$this->assertEquals(['Frais de livraison', '4,50 €', '', FALSE], $this->getArticles($document)[3], 'et la livraison ne le répète pas');

	}

	public function testShippingHasNeitherQuantityNorUnitPrice(): void {

		$cItem = $this->getItemsPro();
		$cItem[] = $this->getShipping(5.5);

		$articles = $this->getArticles($this->getPhoneDocument($this->getOrder($this->getSalePro(['type' => Customer::PRIVATE]), $cItem)));

		$this->assertEquals(4, count($articles));
		$this->assertEquals(['Frais de livraison', '4,50 €', '', FALSE], $articles[3], 'un nom et un montant, sans signe « × » resté seul');

	}

	/** Le montant d'une livraison d'abonnement est compris dans la souscription : aucun prix ne s'y lit, pas même nul. */
	public function testSubscriptionDeliveryShowsNoPrice(): void {

		$document = $this->getPhoneDocument($this->getOrder($this->getSalePro(['profile' => Sale::PASS]), $this->getItemsPro(vatRate: 5.5)));

		$this->assertEquals([
			['Carottes <b>', '', '1,5 kg', TRUE],
			['Poulet prêt à cuire', '', '12 · colis de 6', FALSE],
			['Terrine aux figues', '', '2 u.', FALSE],
		], $this->getArticles($document));

		$this->assertEquals(['TVA 5,5 %'], $this->getPhoneHead($document), 'la tête ne nomme pas un montant que la liste n\'a pas');
		$this->assertEquals([], $this->getTotals($document));

	}

	public function testDiscountsAndCreditNotesKeepTheirSign(): void {

		$getTotals = fn(array $properties) => $this->getTotals($this->getPhoneDocument($this->getOrder($this->getSalePro($properties), $this->getItemsPro())));

		$this->assertEquals([
			['Total avant remise', '168,55 €'],
			['Remise - 10 %', '-16,86 €'],
			['Remise', '-1,50 €'],
			['Total', '150,19 €'],
		], $getTotals(['price' => 150.19, 'discountPercent' => 10, 'discountPercentCalculated' => 10, 'discountValue' => 1.5]), 'les deux remises, en pourcentage puis en euros');

		// L'avoir d'une vente de caisse porte la remise de sa vente en un pourcentage calculé (`Sale::hasCreditNoteDiscount()`)
		$this->assertEquals([
			['Total avant remise', '-75,00 €'],
			['Remise', '7,50 €'],
			['Total', '-67,50 €'],
		], $getTotals(['price' => -67.5, 'priceInitial' => -75.0, 'discountPercentCalculated' => 10]), 'la remise d\'un avoir se lit en une ligne, et réduit ce qui est rendu');

		$cItem = new \Collection([
			$this->getItem(['name' => 'Poulet prêt à cuire', 'packaging' => 6.0, 'number' => -1.0, 'unitPrice' => 12.5, 'price' => -75.0]),
		]);

		$document = $this->getPhoneDocument($this->getOrder($this->getSalePro(['price' => -75.0, 'priceInitial' => -75.0]), $cItem));

		$this->assertEquals([['Poulet prêt à cuire', '-75,00 €', '-6 × 12,50 € · colis de 6', FALSE]], $this->getArticles($document), 'un avoir rend une quantité et un montant');
		$this->assertEquals([['Total', '-75,00 €']], $this->getTotals($document));

	}

	/** Une boutique annonce comme approchant le montant d'un article qui se pèse, et de lui seul. */
	public function testWeighedArticleIsAnnouncedAsApproximate(): void {

		$getAmounts = fn(bool $withApproximate) => array_column($this->getArticles($this->getPhoneDocument(new OrderUi()->getItemsBySale($this->getSalePro(), $this->getItemsPro(), $withApproximate))), 1);

		$this->assertEquals(['environ 6,75 €', '150,00 €', '11,80 €'], $getAmounts(TRUE));
		$this->assertEquals(['6,75 €', '150,00 €', '11,80 €'], $getAmounts(FALSE), 'hors d\'une boutique, le montant est connu');

	}

	/** Le logo suit le nom ; « En conversion » est un mot, rangé avec les mentions de son article. */
	public function testConversionIsReadAmongTheMentions(): void {

		$cItem = $this->getItemsPro(vatRate: 5.5);
		$cItem[1]['organic'] = Item::CONVERSION;

		$this->assertEquals([
			['1,5 kg × 4,50 € / kg', TRUE],
			['12 × 14,00 €12,50 € · colis de 6 · En conversion', FALSE],
			['2 u. × 5,90 € / u.', FALSE],
		], array_map(fn(array $article) => array_slice($article, 2), $this->getArticles($this->getPhoneDocument($this->getOrder($this->getSalePro(), $cItem)))));

		$this->assertEquals(['', 'En conversion', ''], array_column(array_slice($this->getDeskRows($this->getOrder($this->getSalePro(), $cItem)), 1, 3), 2), 'le bureau garde sa colonne');

	}

	/** Ce qu'un article porte sous son nom, chacun sur le sien : le panier que la vente a changé, le contrat qui le livre. */
	public function testMarksStayWithTheirArticle(): void {

		$cItem = $this->getBaskets();
		$cItem[0]['customized'] = TRUE;
		$cItem[] = $this->getItem(['name' => 'Œufs', 'subscription' => new \amap\Subscription(['id' => 51])]);
		$cItem[] = $this->getItem(['name' => 'Pain', 'subscription' => new \amap\Subscription(['id' => 52])]);

		$cSubscription = new \Collection([
			51 => $this->getSubscription(51, 'Œufs <b>'),
			52 => $this->getSubscription(52, 'Pains au levain'),
		]);

		$html = new OrderUi()->getItemsBySale($this->getSalePro(['type' => Customer::PRIVATE]), $cItem, cSubscription: $cSubscription);

		$getMarks = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.item-item-name .badge:not(a)')),
			array_map(fn(\Dom\Element $link) => [$this->getPhoneText($link), $link->getAttribute('href')], iterator_to_array($row->querySelectorAll('.item-item-name a'))),
		], iterator_to_array($document->querySelectorAll('.order-items-article')));

		$marks = [
			['Personnalisé', []],
			['', []],
			['', [['Œufs <b>', '/amap/'.self::AMAP.'/souscriptions/51']]],
			['', [['Pains au levain', '/amap/'.self::AMAP.'/souscriptions/52']]],
		];

		$this->assertEquals($marks, $getMarks($this->getPhoneDocument($html)), 'au téléphone, un lien et un seul par contrat');
		$this->assertEquals($marks, $getMarks($this->getDeskDocument($html)), 'au bureau aussi');

	}

	public function testCompositionFollowsItsBasket(): void {

		$document = $this->getPhoneDocument($this->getOrder($this->getSalePro(['type' => Customer::PRIVATE]), $this->getBaskets()));

		$this->assertEquals([
			['Panier de la semaine', '30,00 €', '2 × 15,00 €'],
			['Carottes', '2 kg'],
			['Persil', '1 kg'],
			['Panier découverte', '9,00 €', '1 × 9,00 €'],
			['Pas de composition connue au 24/12/2026'],
		], array_map(fn(\Dom\Element $row) => $row->matches('.item-item-composition') ?
			array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.item-item-composition-name > span, .item-item-composition-unknown'))), fn(string $text) => $text !== '')) :
			array_slice($this->getArticle($row), 0, 3), iterator_to_array($document->querySelectorAll('tbody:has(> .order-items-article) > tr'))), 'chaque panier est suivi de ses produits, ou de ce qui les remplace');

	}

	/** Le bureau garde ses huit colonnes et leurs textes : ce que la liste du téléphone ajoute n'y est pas montré. */
	public function testTheDeskKeepsItsColumns(): void {

		$rows = $this->getDeskRows($this->getOrder($this->getSalePro(['price' => 167.05, 'discountValue' => 1.5]), $this->getItemsPro()));

		$this->assertEquals([
			['', 'Désignation', '', 'Colisage', 'Quantité', 'Prix unitaire', 'Montant', 'TVA'],
			['', 'Carottes <b>', '', '', '1,5 kg', '4,50 € HT / kg', '6,75 € HT', '5,5 %'],
			['', 'Poulet prêt à cuire', '', '6 u.', '12 u.', '14,00 €HT / u.12,50 € HT / u.', '150,00 € HT', '5,5 %'],
			['', 'Terrine aux figues', '', '', '2 u.', '5,90 € HT / u.', '11,80 € HT', '20 %'],
			['', 'Total avant remise', '', '', '168,55 €', ''],
			['', 'Remise', '', '', '-1,50 €', ''],
			['', 'Total', '', '', '167,05 €', ''],
		], $rows);

		$rows = $this->getDeskRows($this->getOrder($this->getSalePro(), $this->getItemsPro(vatRate: 5.5)));

		$this->assertEquals('TVA', $rows[0][7], 'un taux commun reste sur chaque article');
		$this->assertEquals(['5,5 %', '5,5 %', '5,5 %'], array_column(array_slice($rows, 1, 3), 7));

	}

	private function getOrder(Sale $eSale, \Collection $cItem): string {
		return new OrderUi()->getItemsBySale($eSale, $cItem);
	}

	/** Chaque article comme il se lit : son nom, son montant, la ligne dessous dans l'ordre de l'écran, et son logo bio. */
	private function getArticles(\Dom\HTMLDocument $document): array {
		return array_map($this->getArticle(...), iterator_to_array($document->querySelectorAll('.order-items-article')));
	}

	private function getArticle(\Dom\Element $row): array {

		$details = array_map(fn(string $name) => $this->getPhoneText($row->querySelector('.item-item-'.$name)), ['number', 'unit-price', 'packaging', 'vat', 'organic.order-items-conversion']);

		return [
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			$this->getPhoneText($row->querySelector('.item-item-price.util-table-stack-action')),
			implode(' ', array_filter($details, fn(string $text) => $text !== '')),
			$row->querySelector('.item-item-organic img') !== NULL
		];

	}

	private function getTotals(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			$this->getPhoneText($row->querySelector('.util-table-stack-action')),
		], iterator_to_array($document->querySelectorAll('.order-summary-total')));
	}

	private function getDeskDocument(string $html): \Dom\HTMLDocument {

		$document = $this->getServedDocument($html);

		foreach($document->querySelectorAll('.util-table-stack-card-only, .hide-md-up') as $node) {
			$node->remove();
		}

		return $document;

	}

	private function getDeskRows(string $html): array {
		return array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)), iterator_to_array($this->getDeskDocument($html)->querySelectorAll('tr')));
	}

	private function getSalePro(array $properties = []): Sale {
		return new Sale($properties + [
			'profile' => Sale::SALE,
			'type' => Customer::PRO,
			'hasVat' => TRUE,
			'taxes' => Sale::EXCLUDING,
			'deliveredAt' => '2026-12-24',
			'price' => 168.55,
			'priceInitial' => 168.55,
			'discountPercent' => 0,
			'discountPercentCalculated' => 0,
			'discountValue' => 0.0
		]);
	}

	/** Les trois articles d'une commande, au taux donné, ou à deux taux. */
	private function getItemsPro(?float $vatRate = NULL): \Collection {

		return new \Collection([
			$this->getItem(['name' => 'Carottes <b>', 'organic' => Item::YES, 'unit' => $this->getUnit('kg', 'kg', TRUE), 'number' => 1.5, 'unitPrice' => 4.5, 'price' => 6.75, 'vatRate' => $vatRate ?? 5.5]),
			$this->getItem(['name' => 'Poulet prêt à cuire', 'unit' => $this->getUnit('unit', 'u.', FALSE), 'packaging' => 6.0, 'number' => 2.0, 'unitPrice' => 12.5, 'unitPriceInitial' => 14.0, 'price' => 150.0, 'vatRate' => $vatRate ?? 5.5]),
			$this->getItem(['name' => 'Terrine aux figues', 'unit' => $this->getUnit(NULL, 'u.', FALSE), 'number' => 2.0, 'unitPrice' => 5.9, 'price' => 11.8, 'vatRate' => $vatRate ?? 20.0]),
		]);

	}

	/** Un panier et ses deux produits, puis un panier dont la composition n'est pas connue. */
	private function getBaskets(): \Collection {

		$eUnit = $this->getUnit('kg', 'kg', TRUE);

		return new \Collection([
			$this->getItem([
				'name' => 'Panier de la semaine', 'number' => 2.0, 'unitPrice' => 15.0, 'price' => 30.0,
				'composition' => new Sale(['id' => 31]),
				'cItemIngredient' => new \Collection([
					$this->getItem(['name' => 'Carottes', 'product' => $this->getProduct(11), 'unit' => $eUnit, 'number' => 2.0]),
					$this->getItem(['name' => 'Persil', 'product' => $this->getProduct(12), 'unit' => $eUnit, 'number' => 1.0]),
				])
			]),
			$this->getItem([
				'name' => 'Panier découverte', 'unitPrice' => 9.0, 'price' => 9.0,
				'composition' => new Sale(['id' => 32]),
				'cItemIngredient' => new \Collection()
			]),
		]);

	}

	private function getItem(array $properties): Item {
		return new Item($properties + [
			'product' => new \product\Product(),
			'organic' => Item::NO,
			'customized' => FALSE,
			'composition' => new Sale(),
			'compositionQuantities' => TRUE,
			'subscription' => new \amap\Subscription(),
			'unit' => new \product\Unit(),
			'packaging' => NULL,
			'number' => 1.0,
			'unitPrice' => 0.0,
			'unitPriceInitial' => NULL,
			'price' => 0.0,
			'vatRate' => 5.5
		]);
	}

	private function getShipping(float $vatRate): Item {
		return $this->getItem(['name' => 'Frais de livraison', 'product' => $this->getProduct(14, \product\Product::SHIPPING), 'price' => 4.5, 'vatRate' => $vatRate]);
	}

	private function getSubscription(int $id, string $name): \amap\Subscription {
		return new \amap\Subscription(['id' => $id, 'contract' => new \amap\Contract([
			'name' => $name,
			'producer' => new \amap\Producer(['amap' => new \structure\Structure(['id' => self::AMAP])])
		])]);
	}

	private function getProduct(int $id, string $profile = \product\Product::PLANT): \product\Product {
		return new \product\Product(['id' => $id, 'vignette' => NULL, 'profile' => $profile]);
	}

	/** Une unité du référentiel quand elle a un `fqn`, sinon celle qu'un producteur a écrite. */
	private function getUnit(?string $fqn, string $short, bool $approximate): \product\Unit {
		return new \product\Unit(['id' => 41, 'fqn' => $fqn, 'singular' => ($short === 'kg') ? 'kg' : 'pièce de 230 g', 'plural' => ($short === 'kg') ? 'kg' : 'pièces de 230 g', 'short' => $short, 'approximate' => $approximate]);
	}

}
?>

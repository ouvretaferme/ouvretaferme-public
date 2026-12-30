<?php
namespace selling;

require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les commandes et les factures qu'un client lit au téléphone (`OrderUi::getSales()`, `OrderUi::getInvoices()`) : un rang par
 * document, son montant au bout, et le rang entier qui l'ouvre ou le télécharge. Qui vend est le sujet quand la liste en a
 * plusieurs, et se lit sinon une fois en tête, avec son logo dans les deux cas. Les producteurs d'un client professionnel
 * (`OrderUi::getPro()`) et la tête d'une commande (`OrderUi::getStructureHeader()`) y suivent la même règle du logo.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), et les deux derniers jugent le bureau, où aucune cellule ne
 * change. Le rendu, le glissé et le nom qui ne se touche plus se jugent dans Chrome. Commandes, factures et vendeurs sont
 * écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=selling file=PhoneOrderList
 */
class PhoneOrderListTest extends \Test {

	use \main\ListSwipeFixture;
	use \main\PhoneFixture;

	const TODAY = '2026-11-02 10:00:00';

	/** Un nom de 50 signes, à échapper : coupé ou écrit deux fois, il se lit dans la différence. */
	const NAME_LONG = 'Fromagerie <des Hauts Plateaux> du Cézallier & Fils';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::TODAY);

	}

	/** Trois vendeurs : chaque rang nomme le sien, ouvre sa commande, et glisse vers lui s'il a un site. */
	public function testSeveralSellersNameEachRow(): void {

		$document = $this->getPhoneDocument($this->getOrders([
			$this->getSale(101),
			$this->getSale(102, ['structure' => $this->getSeller(42, self::NAME_LONG, url: NULL), 'taxes' => Sale::EXCLUDING, 'priceExcludingVat' => 12345.6]),
			$this->getSale(103, ['structure' => $this->getSeller(43, 'AMAP du Lac', \structure\Structure::AMAP, url: 'https://www.site-43.test/?q="lac"'), 'isAmapMembership' => TRUE, 'paymentStatus' => Sale::NOT_PAID]),
			$this->getSale(104, ['priceExcludingVat' => -12.0, 'priceIncludingVat' => -12.0]),
		]));

		$rows = $this->getRows($document);

		$this->assertEquals([
			['Les Jardins', 'n° 1101 · 28/10/2026', '12,00 €', '/commande/101'],
			[self::NAME_LONG, 'n° 1102 · 28/10/2026', '12 345,60 € HT', '/commande/102'],
			['AMAP du Lac', 'Cotisation · 28/10/2026 Non payé', '12,00 €', '/commande/103'],
			['Les Jardins', 'n° 1104 Avoir', '-12,00 €', '/commande/104'],
		], array_map($this->readRow(...), $rows), 'le vendeur, le numéro, la date et l\'état, le montant, et ce que le rang ouvre');

		$this->assertEquals([], $this->getTitles($document), 'aucun vendeur ne se lit en tête');

		$this->assertSwipe(['Producteur' => 'https://www.site-41.test/'], $rows[0], 'une commande chez un producteur');
		$this->assertSwipe([], $rows[1], 'une commande chez un producteur sans site');
		$this->assertSwipe(['AMAP' => 'https://www.site-43.test/?q="lac"'], $rows[2], 'une cotisation, chez une AMAP dont l\'adresse porte un guillemet');

	}

	/** Un seul vendeur : son nom s'écrit une fois, et la date devient le sujet, ou le numéro d'un document qui n'en a pas. */
	public function testASingleSellerIsNamedOnceAboveItsOrders(): void {

		$eStructure = $this->getSeller(42, self::NAME_LONG);

		$html = $this->getOrders([
			$this->getSale(101, ['structure' => $eStructure]),
			$this->getSale(102, ['structure' => $eStructure, 'preparationStatus' => Sale::CONFIRMED, 'deliveredAt' => NULL]),
			$this->getSale(103, ['structure' => $eStructure, 'priceExcludingVat' => -12.0, 'priceIncludingVat' => -12.0]),
			$this->getSale(104, ['structure' => $eStructure, 'pass' => new \pass\Pass(['id' => 81])]),
		]);

		$document = $this->getPhoneDocument($html);
		$rows = $this->getRows($document);

		$this->assertEquals([self::NAME_LONG], $this->getTitles($document));
		$this->assertEquals([
			['28/10/2026', 'n° 1101', '12,00 €', '/commande/101'],
			['Non planifiée', 'n° 1102 Confirmé', '12,00 €', '/commande/102'],
			['n° 1103', 'Avoir', '-12,00 €', '/commande/103'],
			['n° 1104', 'Souscrit', '12,00 €', '/commande/104'],
		], array_map($this->readRow(...), $rows));

		$this->assertEquals(1, mb_substr_count($document->body->textContent, self::NAME_LONG), 'aucun rang ne le redit');
		$this->assertSwipe(['Producteur' => 'https://www.site-42.test/'], $this->getRows($this->getServedDocument($html))[0], 'le glissé garde le chemin de son site');

	}

	/** Le logo que le bureau montre devant un vendeur se lit au téléphone à côté de son nom, à chaque rang ou une fois en tête. */
	public function testTheLogoStaysWithItsSeller(): void {

		$eStructure = $this->getSeller(42, self::NAME_LONG);
		$eStructureWithoutLogo = $this->getSeller(43, 'AMAP du Lac', \structure\Structure::AMAP, hasLogo: FALSE);

		$lists = [
			'commandes' => fn(\structure\Structure ...$sellers) => $this->getOrders(array_map(fn(\structure\Structure $eStructure) => $this->getSale(101, ['structure' => $eStructure]), $sellers)),
			'factures' => fn(\structure\Structure ...$sellers) => $this->getInvoices(array_map(fn(\structure\Structure $eStructure) => $this->getInvoice(201, ['structure' => $eStructure]), $sellers)),
		];

		foreach($lists as $case => $getList) {

			$html = $getList($eStructure, $eStructureWithoutLogo, $this->getSeller(41, 'Les Jardins'));
			$document = $this->getPhoneDocument($html);

			$this->assertEquals([
				[self::NAME_LONG, ['0000000000000000042p.png']],
				['AMAP du Lac', []],
				['Les Jardins', ['0000000000000000041p.png']],
			], array_map(fn(\Dom\Element $row) => [$this->getPhoneText($row->querySelector('.util-list-subject')), $this->readLogos($row->querySelector('.util-list-subject'))], $this->getRows($document)), $case.', trois vendeurs : chaque rang porte le logo de celui qu\'il nomme');

			$html = $getList($eStructure, $eStructure);
			$document = $this->getPhoneDocument($html);

			$this->assertEquals([['0000000000000000042p.png'], ['0000000000000000042p.png']], array_map($this->readLogos(...), $this->getRows($this->getDesktopDocument($html))), $case.', un vendeur : le bureau montre son logo à chaque rang');
			$this->assertEquals([[self::NAME_LONG, ['0000000000000000042p.png']]], array_map(fn(\Dom\Element $title) => [$this->getPhoneText($title), $this->readLogos($title)], iterator_to_array($document->querySelectorAll('tbody > .tr-title'))), $case.', un vendeur : son logo se lit en tête, avec son nom');
			$this->assertEquals([[], []], array_map($this->readLogos(...), $this->getRows($document)), $case.', un vendeur : aucun rang ne le redit');

			$document = $this->getPhoneDocument($getList($eStructureWithoutLogo));

			$this->assertEquals(['AMAP du Lac'], $this->getTitles($document), $case.', un vendeur sans logo se nomme en tête');
			$this->assertEquals([], $this->readLogos($document->body), $case.', un vendeur sans logo : aucune image à sa place');

		}

	}

	/** Le titre de la page d'un professionnel nomme son producteur : la liste ne le redit pas, et ne mène pas à son site. */
	public function testAProfessionalReadsNoSeller(): void {

		$orders = new OrderUi()->getSales(new \Collection([$this->getSale(101), $this->getSale(102, ['deliveredAt' => '2026-11-09', 'preparationStatus' => Sale::CONFIRMED])]), Customer::PRO, []);

		$this->assertEquals([
			['28/10/2026', 'n° 1101', '12,00 €', '/commande/101'],
			['09/11/2026', 'n° 1102 Confirmé', '12,00 €', '/commande/102'],
		], array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($orders))));

		$invoices = new OrderUi()->getInvoices(new \Collection([$this->getInvoice(201)]), Customer::PRO, []);

		$this->assertEquals([['30/10/2026', 'FA201', '24,00 €', '/factures/201/telecharger']], array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($invoices))));

		$readSeller = fn(string $html) => [str_contains($html, 'Les Jardins'), str_contains($html, 'site-41')];

		$this->assertEquals([FALSE, FALSE], $readSeller($orders), 'commandes : ni nom, ni site');
		$this->assertEquals([FALSE, FALSE], $readSeller($invoices), 'factures : ni nom, ni site');
		$this->assertEquals([TRUE, TRUE], $readSeller($this->getOrders([$this->getSale(101)])), 'témoin : la même commande, lue par un particulier');
		$this->assertEquals([TRUE, TRUE], $readSeller($this->getInvoices([$this->getInvoice(201)])), 'témoin : la même facture, lue par un particulier');

	}

	/** Chaque carte nomme son producteur, puis le client et ses commandes, et ouvre les commandes de ce producteur-là. */
	public function testAProfessionalReadsHisProducersFirst(): void {

		$html = new OrderUi()->getPro(new \Collection([
			$this->getCustomer($this->getSeller(41, 'Les Jardins'), 'Traiteur <du Grand Marché>', 7),
			$this->getCustomer($this->getSeller(42, self::NAME_LONG), 'Le Traiteur', 1),
			$this->getCustomer($this->getSeller(43, 'Le Verger', hasLogo: FALSE), 'Le Traiteur', 0),
		]));

		// Le dernier nombre compte les blocs de la carte : le logo quand il y en a un, le texte et le chevron
		$cards = [
			['Les JardinsTraiteur <du Grand Marché> · 7 commandes', '/commandes/professionnels/41', ['0000000000000000041p.png'], 3],
			[self::NAME_LONG.'Le Traiteur · 1 commande', '/commandes/professionnels/42', ['0000000000000000042p.png'], 3],
			['Le VergerLe Traiteur', '/commandes/professionnels/43', [], 2],
		];

		$readCards = fn(\Dom\HTMLDocument $document) => array_map(
			fn(\Dom\Element $link) => [$this->getPhoneText($link), $link->getAttribute('href'), $this->readLogos($link), $link->firstElementChild->childElementCount],
			iterator_to_array($document->querySelectorAll('a'))
		);

		$this->assertEquals($cards, $readCards($this->getPhoneDocument($html)), 'le téléphone');
		$this->assertEquals($cards, $readCards($this->getDesktopDocument($html)), 'le bureau');

		// La classe du socle fait des cartes une liste au téléphone, forme que le HTML ne montre pas autrement
		$isList = fn(string $html) => $this->getServedDocument($html)->body->firstElementChild->classList->contains('util-cards-rows-sm-down');

		$this->assertTrue($isList($html), 'trois producteurs se lisent en rangs');
		$this->assertFalse($isList(new OrderUi()->getPro(new \Collection([$this->getCustomer($this->getSeller(41, 'Les Jardins'), 'Le Traiteur', 7)]))), 'un seul producteur reste une carte');

	}

	/** La tête d'une commande garde le logo du producteur au téléphone, et ne garde la place d'un logo absent qu'au bureau. */
	public function testTheHeadLeavesNoRoomForAMissingLogo(): void {

		$getHead = fn(bool $hasLogo) => new OrderUi()->getStructureHeader($this->getSeller(42, self::NAME_LONG, hasLogo: $hasLogo), $this->getCustomer($this->getSeller(42, self::NAME_LONG), 'Léonie', 0));

		// Les blocs de premier niveau de la tête, l'image et le texte
		$countBlocks = fn(\Dom\HTMLDocument $document) => $document->body->firstElementChild->childElementCount;

		$this->assertEquals(['0000000000000000042p.png'], $this->readLogos($this->getPhoneDocument($getHead(TRUE))->body), 'le logo se lit au téléphone');
		$this->assertEquals([2, 2], [$countBlocks($this->getPhoneDocument($getHead(TRUE))), $countBlocks($this->getDesktopDocument($getHead(TRUE)))], 'avec un logo');
		$this->assertEquals([1, 2], [$countBlocks($this->getPhoneDocument($getHead(FALSE))), $countBlocks($this->getDesktopDocument($getHead(FALSE)))], 'sans logo, le téléphone n\'a que le texte');
		$this->assertEquals(self::NAME_LONG, $this->getPhoneText($this->getPhoneDocument($getHead(FALSE))->querySelector('h1')), 'le nom reste');

	}

	/** Le 2 novembre, seul « Livré » se tait, et seulement quand la date du rang le dit. */
	public function testDeliveredIsOnlyLeftToItsDate(): void {

		$sales = [
			['Livré', '', []],
			['Livré', '', ['deliveredAt' => '2026-11-02']],
			['Livré', 'Livré', ['deliveredAt' => '2026-11-03']],
			['Confirmé', 'Confirmé', ['preparationStatus' => Sale::CONFIRMED]],
			['Annulé', 'Annulé', ['preparationStatus' => Sale::CANCELED]],
			['Payée', 'Payée', ['eDateEnrollmentSale' => new \payment\DateEnrollmentSale(['id' => 91])]],
			['Terminé', 'Terminé', ['pass' => new \pass\Pass(['id' => 81]), 'credited' => 0.0, 'ePassStatus' => new \pass\Pass(['status' => \pass\Pass::CLOSED, 'canceledAt' => NULL])]],
		];

		$cSale = [];

		foreach($sales as $position => [, , $values]) {
			$cSale[] = $this->getSale(101 + $position, $values);
		}

		$html = $this->getOrders($cSale);
		$getStatuses = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.sale-item-status')), $this->getRows($document));

		$this->assertEquals(array_column($sales, 0), $getStatuses($this->getServedDocument($html)), 'le bureau dit chaque état');
		$this->assertEquals(array_column($sales, 1), $getStatuses($this->getPhoneDocument($html)), 'le téléphone');

	}

	/** Le rang télécharge sa facture. Celle dont le document n'est pas encore fait n'ouvre rien, et HT seul se dit. */
	public function testAnInvoiceIsDownloadedByItsRow(): void {

		$cInvoice = [
			$this->getInvoice(201),
			$this->getInvoice(202, ['content' => new PdfContent()]),
			$this->getInvoice(203, ['structure' => $this->getSeller(42, self::NAME_LONG), 'taxes' => Invoice::EXCLUDING, 'priceExcludingVat' => 12345.6]),
		];

		$html = $this->getInvoices($cInvoice);
		$rows = $this->getRows($this->getPhoneDocument($html));

		$this->assertEquals([
			['Les Jardins', 'FA201 · 30/10/2026', '24,00 €', '/factures/201/telecharger'],
			['Les Jardins', 'FA202 · 30/10/2026', '24,00 €', NULL],
			[self::NAME_LONG, 'FA203 · 30/10/2026', '12 345,60 € HT', '/factures/203/telecharger'],
		], array_map($this->readRow(...), $rows));

		$downloads = iterator_to_array($this->getServedDocument($html)->querySelectorAll('a[href="/factures/201/telecharger"]'));

		$this->assertEquals(
			[[TRUE, TRUE], [TRUE, TRUE]],
			array_map(fn(\Dom\Element $link) => [$link->hasAttribute('data-ajax-download'), $link->hasAttribute('data-waiter')], $downloads),
			'le bouton du bureau et le rang du téléphone téléchargent sans quitter la page, et font patienter'
		);

		$this->assertSwipe(['Producteur' => 'https://www.site-41.test/'], $rows[1], 'une facture sans document garde le chemin de son producteur');

		$document = $this->getPhoneDocument($this->getInvoices(array_slice($cInvoice, 0, 2)));

		$this->assertEquals(['Les Jardins'], $this->getTitles($document), 'un seul vendeur se lit en tête');
		$this->assertEquals([
			['30/10/2026', 'FA201', '24,00 €', '/factures/201/telecharger'],
			['30/10/2026', 'FA202', '24,00 €', NULL],
		], array_map($this->readRow(...), $this->getRows($document)));

	}

	/** Une liste vide le dit : au téléphone, sa tête cachée laissait un écran blanc. */
	public function testAnEmptyListSaysSo(): void {

		foreach([Customer::PRIVATE, Customer::PRO] as $type) {
			$this->assertEquals('Aucune commande', $this->getPhoneText($this->getPhoneDocument(new OrderUi()->getSales(new \Collection(), $type, []))->body), 'commandes, '.$type);
			$this->assertEquals('Aucune facture', $this->getPhoneText($this->getPhoneDocument(new OrderUi()->getInvoices(new \Collection(), $type, []))->body), 'factures, '.$type);
		}

	}

	/** Le bureau garde ses six colonnes, leurs textes et leurs liens, qu'un ou plusieurs vendeurs les remplissent. */
	public function testTheDeskKeepsItsOrders(): void {

		$sales = [
			$this->getSale(101, ['deliveredAt' => '2026-11-02']),
			$this->getSale(102, ['preparationStatus' => Sale::CANCELED, 'taxes' => Sale::EXCLUDING]),
			$this->getSale(103, ['priceExcludingVat' => -12.0, 'priceIncludingVat' => -12.0]),
		];

		$rows = [
			['1101', 'Les Jardins', '02/11/2026', 'Livré', '2', '12,00 €'],
			['1102', 'Les Jardins', '28/10/2026', 'Annulé', '2', '10,00 € HT'],
			['1103', 'Les Jardins', '', 'Avoir', '2', '-12,00 €'],
		];

		$html = $this->getOrders($sales);

		$this->assertEquals([['Numéro', 'Producteur', 'Livraison', 'Statut', 'Produits', 'Montant'], ...$rows], $this->readDesk($html), 'un vendeur');
		$this->assertEquals([['/commande/101', 'https://www.site-41.test/'], ['/commande/102', 'https://www.site-41.test/'], ['/commande/103', 'https://www.site-41.test/']], $this->readDeskLinks($html), 'le numéro et le nom, seuls liens du rang');

		$sales[] = $this->getSale(104, ['structure' => $this->getSeller(43, 'AMAP du Lac', \structure\Structure::AMAP), 'isAmapMembership' => TRUE, 'paymentStatus' => Sale::NOT_PAID]);

		$this->assertEquals([['Numéro', 'Producteur ou AMAP', 'Livraison', 'Statut', 'Produits', 'Montant'], ...$rows, ['Cotisation', 'AMAP du Lac', '28/10/2026', 'Non payé', '2', '12,00 €']], $this->readDesk($this->getOrders($sales)), 'deux vendeurs');

		$this->assertEquals([
			['Numéro', 'Livraison', 'Statut', 'Produits', 'Montant'],
			['1101', '02/11/2026', 'Livré', '2', '12,00 €'],
		], $this->readDesk(new OrderUi()->getSales(new \Collection([$sales[0]]), Customer::PRO, [])), 'un professionnel');

	}

	public function testTheDeskKeepsItsInvoices(): void {

		$html = $this->getInvoices([$this->getInvoice(201), $this->getInvoice(202, ['content' => new PdfContent()])]);

		$this->assertEquals([
			['Numéro', 'Producteur', 'Date', 'Montant', ''],
			['FA201', 'Les Jardins', '30/10/2026', '24,00 € TTC', 'Télécharger'],
			['FA202', 'Les Jardins', '30/10/2026', '24,00 € TTC', ''],
		], $this->readDesk($html));

		$this->assertEquals([['https://www.site-41.test/', '/factures/201/telecharger'], ['https://www.site-41.test/']], $this->readDeskLinks($html));

	}

	private function getOrders(array $sales): string {
		return new OrderUi()->getSales(new \Collection($sales), Customer::PRIVATE, $this->getTypes($sales));
	}

	private function getInvoices(array $invoices): string {
		return new OrderUi()->getInvoices(new \Collection($invoices), Customer::PRIVATE, $this->getTypes($invoices));
	}

	private function getTypes(array $elements): array {
		return array_unique(array_map(fn(\Element $e) => $e['structure']['type'], $elements));
	}

	private function getRows(\Dom\HTMLDocument $document): array {
		return iterator_to_array($document->querySelectorAll('tbody > tr:not(.tr-title)'));
	}

	private function getTitles(\Dom\HTMLDocument $document): array {
		return array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('tbody > .tr-title')));
	}

	/**
	 * Un rang comme le téléphone le lit : son sujet, la ligne dessous avec les libellés que la feuille imprime, le montant, et
	 * l'adresse que le rang entier ouvre, NULL si rien ne le couvre.
	 */
	private function readRow(\Dom\Element $row): array {

		$line = [];

		foreach($row->querySelectorAll('td:not(.util-list-subject, .util-table-stack-action, .util-list-swipe)') as $cell) {
			$text = $this->getPhoneText($cell);
			if($text !== '') {
				$line[] = trim($cell->getAttribute('data-label').' '.$text);
			}
		}

		$cover = $row->querySelector('a.util-link-cover');
		$name = $this->getPhoneText($cover?->querySelector('.util-icon-name'));

		return [
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			implode(' ', $line),
			trim(str_replace($name, '', $this->getPhoneText($row->querySelector('.util-table-stack-action-text')))),
			$cover?->getAttribute('href'),
		];

	}

	/** Le nom de fichier de chaque logo que porte un élément. */
	private function readLogos(\Dom\Element $element): array {

		$logos = [];

		foreach($element->querySelectorAll('[style*="/structure-logo/"]') as $logo) {
			preg_match('/url\(([^)]+)\)/', $logo->getAttribute('style'), $matches);
			$logos[] = basename(parse_url($matches[1], PHP_URL_PATH));
		}

		return $logos;

	}

	private function readDesk(string $html): array {
		return array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)), iterator_to_array($this->getDesktopDocument($html)->querySelectorAll('tr')));
	}

	private function readDeskLinks(string $html): array {
		return array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a'))), $this->getRows($this->getDesktopDocument($html)));
	}

	private function getSale(int $id, array $values = []): Sale {

		return new Sale($values + [
			'id' => $id,
			'document' => 1000 + $id,
			'structure' => $this->getSeller(41, 'Les Jardins'),
			'profile' => Sale::SALE,
			'preparationStatus' => Sale::DELIVERED,
			'deliveredAt' => '2026-10-28',
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 12.0,
			'items' => 2,
			'isAmapMembership' => FALSE,
			'paymentStatus' => NULL,
			'paidAt' => NULL,
			'invoice' => new Invoice(),
			'credited' => 0.0,
			'pass' => new \pass\Pass(),
			'ePassStatus' => new \pass\Pass(),
			'duplicateOf' => new Sale(),
		]);

	}

	private function getInvoice(int $id, array $values = []): Invoice {

		return new Invoice($values + [
			'id' => $id,
			'number' => 'FA'.$id,
			'structure' => $this->getSeller(41, 'Les Jardins'),
			'date' => '2026-10-30',
			'taxes' => Invoice::INCLUDING,
			'hasVat' => TRUE,
			'priceExcludingVat' => 20.0,
			'priceIncludingVat' => 24.0,
			'content' => new PdfContent(['id' => 71]),
		]);

	}

	private function getCustomer(\structure\Structure $eStructure, string $name, int $nSale): Customer {

		return new Customer([
			'id' => 500 + $eStructure['id'],
			'structure' => $eStructure,
			'name' => $name,
			'number' => NULL,
			'nSale' => $nSale,
		]);

	}

	private function getSeller(int $id, string $name, string $type = \structure\Structure::PRODUCER, ?string $url = '', bool $hasLogo = TRUE): \structure\Structure {

		return new \structure\Structure([
			'id' => $id,
			'name' => $name,
			'type' => $type,
			'logo' => $hasLogo ? sprintf('%019dp#DC7859001', $id) : NULL,
			'url' => ($url === '') ? 'https://www.site-'.$id.'.test/' : $url,
		]);

	}

}
?>

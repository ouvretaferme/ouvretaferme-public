<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Photographie du comportement actuel des exports CSV des ventes, des articles
 * et des factures (commercialisation/selling/page/csv.p.php) et de l'import CSV
 * des prix (produit, catalogue, client, groupe).
 *
 * Les exports étaient comparés à un recomptage SQL des données réelles de la structure : le test
 * réécrivait la requête du Lib et en vérifiait le nombre de lignes, ce qui passait au vert quelle
 * que soit la valeur des colonnes exportées et tombait au rouge dès qu'un rechargement de la base
 * déplaçait une vente. Chaque cas pose désormais ses ventes sur une année révolue que la structure
 * n'a jamais servie, et l'export de cette année ne contient qu'elles : le nombre de lignes est
 * connu d'avance et chaque colonne se vérifie, sur les lignes que la page rend sous ses titres.
 * Les ventes d'un abonnement ont leur cas dans `commercialisation/pass/test/Stats.t.php`.
 *
 * Un fichier de prix se dépose par sa page (`selling/csv:doImportPrices`), posé par
 * `\Upload::simulate()` comme un tableur l'enregistre, et s'importe par la sienne
 * (`selling/csv:doCreatePrices`).
 *
 * Écrit sur l'existant avant le chantier variantes-de-produits, à rejouer avant
 * chaque lot.
 *
 * Isolation : une transaction par méthode, annulée en tearDown() ; Redis n'est
 * pas transactionnel, chaque cas finit par resetPrices(). Aucun rollBack() sur
 * les chemins joués (CsvLib::importCustomers() n'est pas appelé).
 *
 * Lancement : dev/test package=selling file=CsvExport
 */
class CsvExportTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/**
	 * L'année sur laquelle chaque export est mesuré.
	 *
	 * Elle est antérieure à l'existence du produit, donc aucune vente ne peut l'atteindre autrement
	 * que par ce fichier, et elle est révolue, donc aucune horloge ne la périme. Une année courante
	 * ferait dépendre le compte de ce que la structure a vendu le jour du lancement.
	 */
	private const YEAR = 2012;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function tearDown(): void {

		CsvLib::resetPrices($this->eStructure);

		parent::tearDown();

		// Le réglage de saisie des prix revient avec la transaction, pas la copie que le processus en garde
		\product\ConfigurationLib::forget($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** La date de livraison des ventes du cas, dans l'année morte. */
	private function getDeliveredAt(int $day = 1): string {
		return self::YEAR.'-06-'.str_pad((string)$day, 2, '0', STR_PAD_LEFT);
	}

	/**
	 * Une vente livrée de l'année morte, avec ses articles : produit, nombre, prix unitaire, puis colis et taux de TVA.
	 *
	 * `SaleLib::create()` ne date pas la vente du jour : `deliveredAt` est porté par l'appelant, et
	 * c'est cette date que l'article recopie et que l'export filtre. La base des prix suit le client,
	 * hors taxes pour un professionnel, là où le décor vend toutes taxes comprises à tout le monde.
	 */
	private function createSaleDelivered(Customer $eCustomer, array $items, int $day = 1, array $properties = []): Sale {

		$eSale = $this->createSale($eCustomer, $properties + [
			'deliveredAt' => $this->getDeliveredAt($day),
			'taxes' => ($eCustomer['type'] === Customer::PRO) ? Sale::EXCLUDING : Sale::INCLUDING,
		]);

		foreach($items as [$eProduct, $number, $unitPrice, $packaging, $vatRate]) {
			$this->createItemPackaged($eSale, $eProduct, $number, $unitPrice, $packaging, $vatRate);
		}

		return SaleLib::getById($eSale['id']);

	}

	/** Une vente que l'export du cas ne prend pas, reconnaissable à ses 8 unités. */
	private function createSaleOutside(array $properties = []): Sale {
		return $this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 8.0, 2.7, NULL, 5.5]], properties: $properties);
	}

	/** Hors de l'export : une vente qui n'est pas livrée, un achat, une vente sans article, la veille et le lendemain de l'année, et une vente d'une autre structure. */
	private function createSalesOutside(): void {

		$this->createSaleOutside(['preparationStatus' => Sale::CONFIRMED]);
		$this->createSaleOutside(['profile' => Sale::PURCHASE]);
		$this->createSale($this->getCustomer(), ['deliveredAt' => $this->getDeliveredAt()]);
		$this->createSaleOutside(['deliveredAt' => (self::YEAR - 1).'-12-31']);
		$this->createSaleOutside(['deliveredAt' => (self::YEAR + 1).'-01-01']);

		$eSaleOther = $this->createSaleOutside();

		// En base : l'export ne lit que la structure de la vente et celle de l'article
		Sale::model()->update($eSaleOther, ['structure' => $this->getStructureOther()]);
		Item::model()->whereSale($eSaleOther)->update(['structure' => $this->getStructureOther()]);

	}

	private function getStructureOther(): \structure\Structure {
		return new \structure\Structure(['id' => \structure\FixtureLib::F2]);
	}

	/** Un article posté comme par le formulaire (`createItem()` du décor), avec son colis et son taux, que ce décor ne pose pas. */
	private function createItemPackaged(Sale $eSale, \product\Product $eProduct, float $number, float $unitPrice, ?float $packaging, float $vatRate): void {

		$input = array_map(fn(mixed $value) => [$value], [
			'product' => $eProduct['id'],
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eProduct['name'],
			'packaging' => $packaging ?? '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $unitPrice,
			'unitPriceDiscount' => '',
			'number' => $number,
			'price' => '',
			'vatRate' => $vatRate,
		]);

		// Une ligne de caisse nomme l'article du marché dont elle vient
		if($eSale['marketParent']->notEmpty()) {
			$input['parent'] = [Item::model()->whereSale($eSale['marketParent'])->whereProduct($eProduct)->getValue('id')];
		}

		$fw = new \FailWatch();
		$cItem = ItemLib::buildFromInput($eSale, $input, TRUE);
		$this->assertTrue($fw->ok(), 'article de la vente refusé : '.json_encode($fw->get()));

		ItemLib::createCollection($eSale, $cItem);

	}

	/** Un règlement de la vente ou de la facture, par le mode de la structure. */
	private function createPayment(Sale|Invoice $e, string $fqn, string $status, float $amount): void {

		\payment\PaymentTransactionLib::createForTransaction($e, new \payment\Payment([
			'method' => $this->getMethod($fqn),
			'status' => $status,
			'amountIncludingVat' => $amount,
			'paidAt' => ($status === \payment\Payment::PAID) ? $this->getDeliveredAt() : NULL,
		]));

	}

	private function getMethod(string $fqn): \payment\Method {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $fqn);

		$this->assertDecorPresent($eMethod->notEmpty(), 'le mode de règlement « '.$fqn.' » de la structure '.static::STRUCTURE);

		return $eMethod;

	}

	/**
	 * Un export tel que sa page le rend, chaque ligne sous les titres de la première. Les titres et les lignes viennent de
	 * deux méthodes : une colonne de trop dans l'une décale le fichier sans rien lever.
	 */
	private function getExport(string $request, string $name, string $method, array $input): array {

		$thrown = $this->replayPage($request, $name, $method, $this->getAdmin(), $input);

		if($thrown instanceof \CsvAction === FALSE) {
			$this->assertFail('la page rend le fichier ('.$this->describeThrown($thrown).')');
			return [];
		}

		$lines = new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($thrown);
		$header = array_shift($lines);

		// Deux colonnes du même titre se confondraient dans les lignes rendues
		$this->assertEquals(array_unique($header), $header, 'chaque titre une seule fois');

		$export = [];

		foreach($lines as $line) {

			if($this->assertEquals(count($header), count($line), 'autant de colonnes que de titres') === FALSE) {
				return [];
			}

			$export[] = array_combine($header, $line);

		}

		return $export;

	}

	/** L'export de l'année morte par sa page. */
	private function getExportOfYear(string $name): array {
		return $this->getExport('selling/csv', $name, 'GET', ['id' => (string)$this->eStructure['id'], 'year' => (string)self::YEAR]);
	}

	/**
	 * L'année de travail est-elle bien vide pour cette structure ?
	 *
	 * Ce n'est pas une lecture de l'existant dont le test dépendrait, c'est l'inverse : la preuve
	 * que ce qu'il comptera ensuite vient de lui seul. Si la structure de dev finissait par porter
	 * une vente de cette année, le fichier le dirait au lieu de compter faux.
	 */
	private function assertYearIsEmpty(): bool {

		return $this->assertEquals(
			0,
			Sale::model()
				->whereStructure($this->eStructure)
				->where('EXTRACT(YEAR FROM deliveredAt) = '.self::YEAR)
				->count(),
			'aucune vente de la structure en '.self::YEAR.' avant que le test ne pose les siennes'
		);

	}

	/** Export des articles : une ligne par article livré de l'année, compte et unité du produit. */
	public function testExportItems(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		// Le cas porte sur la colonne exportée, pas sur la configuration comptable de la structure :
		// les deux comptes se posent sur le produit, après sa création, qui les dériverait de cette
		// configuration (`ProductLib::create()`) et n'en trouve aucune sur le décor.
		$accountPro = '70111';
		$accountPrivate = '70112';

		$eProductAccounted = $this->createProduct('Courgette comptée');

		$eProductAccounted['proAccountNumber'] = $accountPro;
		$eProductAccounted['privateAccountNumber'] = $accountPrivate;

		\product\ProductLib::update($eProductAccounted, ['privateAccountNumber', 'proAccountNumber']);

		$eProductReloaded = \product\ProductLib::getById($eProductAccounted['id']);

		$this->assertEquals([$accountPro, $accountPrivate], [$eProductReloaded['proAccountNumber'], $eProductReloaded['privateAccountNumber']], 'le produit porte ses deux comptes');

		$eProductWithout = $this->createProduct('Courgette sans compte');

		$eProductWithout['privateAccountNumber'] = NULL;
		$eProductWithout['proAccountNumber'] = NULL;

		\product\ProductLib::update($eProductWithout, ['privateAccountNumber', 'proAccountNumber']);

		// Le premier et le dernier jour de l'année en sont
		$eSalePro = $this->createSaleDelivered($this->getCustomerPro(), [[$eProductAccounted, 2.0, 1.9, 10.0, 5.5]], properties: ['deliveredAt' => self::YEAR.'-01-01']);
		$eSalePrivate = $this->createSaleDelivered($this->getCustomer(), [[$eProductAccounted, 2.0, 2.7, NULL, 5.5], [$eProductWithout, 1.0, 3.0, NULL, 20.0]], properties: ['deliveredAt' => self::YEAR.'-12-31', 'discountPercent' => 10]);
		$eInvoice = $this->createInvoiceGenerated($eSalePrivate);

		$this->createSalesOutside();

		$cItem = Item::model()
			->select(['id', 'sale', 'product'])
			->whereSale('IN', [$eSalePro, $eSalePrivate])
			->getCollection();

		$getItem = fn(Sale $eSale, \product\Product $eProduct): ?int => $cItem->find(fn(Item $eItem) => $eItem['sale']->is($eSale) and $eItem['product']->is($eProduct), limit: 1)['id'] ?? NULL;

		// Le compte suit le type de la vente, pas celui du produit, et reste vide sur un produit sans aucun compte
		$this->assertEquals([
			[
				'sale_id' => $eSalePro['document'],
				'invoice_id' => '',
				'item_id' => $getItem($eSalePro, $eProductAccounted),
				'label' => 'Courgette comptée',
				'product_id' => $eProductAccounted['id'],
				'product_type' => 'simple',
				'product_account' => \account\AccountLabelLib::pad($accountPro),
				'customer_name' => $this->getCustomerPro()['name'],
				'type' => 'Professionnel',
				'delivery_date' => '01/01/2012',
				'quantity' => '20',
				'unit' => 'kg',
				'amount' => '38',
				'vat' => '5,5',
				'net_amount_excluding_vat' => '38',
				'net_amount_including_vat' => '40,09',
			],
			[
				'sale_id' => $eSalePrivate['document'],
				'invoice_id' => $eInvoice['number'],
				'item_id' => $getItem($eSalePrivate, $eProductAccounted),
				'label' => 'Courgette comptée',
				'product_id' => $eProductAccounted['id'],
				'product_type' => 'simple',
				'product_account' => \account\AccountLabelLib::pad($accountPrivate),
				'customer_name' => $this->getCustomer()['name'],
				'type' => 'Particulier',
				'delivery_date' => '31/12/2012',
				'quantity' => '2',
				'unit' => 'kg',
				'amount' => '5,4',
				'vat' => '5,5',
				'net_amount_excluding_vat' => '4,61',
				'net_amount_including_vat' => '4,86',
			],
			[
				'sale_id' => $eSalePrivate['document'],
				'invoice_id' => $eInvoice['number'],
				'item_id' => $getItem($eSalePrivate, $eProductWithout),
				'label' => 'Courgette sans compte',
				'product_id' => $eProductWithout['id'],
				'product_type' => 'simple',
				'product_account' => '',
				'customer_name' => $this->getCustomer()['name'],
				'type' => 'Particulier',
				'delivery_date' => '31/12/2012',
				'quantity' => '1',
				'unit' => 'kg',
				'amount' => '3',
				'vat' => '20',
				'net_amount_excluding_vat' => '2,25',
				'net_amount_including_vat' => '2,7',
			],
		], $this->getExportOfYear('exportItems'), 'les trois articles livrés de l\'année, et eux seuls');

	}

	/** Le compte posé sur l'article passe avant ceux du produit, et une vente à un professionnel se rabat sur le compte de particulier. */
	public function testExportItemsFindsTheAccount(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$eProductPrivate = $this->createProduct('Courgette au détail');
		$eProductPrivate['privateAccountNumber'] = '70112';
		$eProductPrivate['proAccountNumber'] = NULL;
		\product\ProductLib::update($eProductPrivate, ['privateAccountNumber', 'proAccountNumber']);

		$eProductItem = $this->createProduct('Courgette au compte de l\'article');
		$eProductItem['privateAccountNumber'] = '70112';
		$eProductItem['proAccountNumber'] = '70111';
		\product\ProductLib::update($eProductItem, ['privateAccountNumber', 'proAccountNumber']);

		$eSale = $this->createSaleDelivered($this->getCustomerPro(), [[$eProductPrivate, 1.0, 1.9, NULL, 5.5], [$eProductItem, 1.0, 1.9, NULL, 5.5]]);

		// En base : l'export ne lit que le numéro de l'article
		Item::model()
			->whereSale($eSale)
			->whereProduct($eProductItem)
			->update(['accountNumber' => '70113']);

		$this->assertEquals([
			'Courgette au détail' => \account\AccountLabelLib::pad('70112'),
			'Courgette au compte de l\'article' => \account\AccountLabelLib::pad('70113'),
		], array_column($this->getExportOfYear('exportItems'), 'product_account', 'label'), 'le compte de chaque article');

	}

	/** Un produit composé et ses ingrédients ont chacun leur ligne, que son type distingue. */
	public function testExportItemsNamesTheProductType(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$eProductComposed = $this->createProduct('Panier de légumes');
		$eProductIngredient = $this->createProduct('Navet du panier');

		$eSale = $this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 1.0, 2.7, NULL, 5.5], [$eProductComposed, 1.0, 12.0, NULL, 5.5], [$eProductIngredient, 1.0, 3.0, NULL, 5.5]]);

		// Sans build() ni composition du catalogue : l'export ne lit que ces deux liens
		$cItem = Item::model()
			->select(['id', 'product'])
			->whereSale($eSale)
			->getCollection(index: 'product');

		Item::model()->update($cItem[$eProductComposed['id']], ['composition' => $eSale]);
		Item::model()->update($cItem[$eProductIngredient['id']], ['ingredientOf' => $cItem[$eProductComposed['id']]]);

		$this->assertEquals([
			'Courgette du décor' => 'simple',
			'Panier de légumes' => 'composed',
			'Navet du panier' => 'ingredient',
		], array_column($this->getExportOfYear('exportItems'), 'product_type', 'label'), 'le type de chaque ligne');

	}

	/** Export des ventes : une ligne par vente livrée de l'année. */
	public function testExportSales(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$eSalePrivate = $this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 5.5]], properties: ['discountPercent' => 10, 'shop' => $this->getShop()]);
		$eInvoice = $this->createInvoiceGenerated($eSalePrivate);
		$this->createPayment(SaleLib::getById($eSalePrivate['id']), \payment\MethodLib::CASH, \payment\Payment::PAID, 4.86);

		$eSalePro = $this->createSaleDelivered($this->getCustomerPro(), [[$this->getProduct(), 2.0, 1.9, 10.0, 5.5], [$this->getProductOther(), 4.0, 2.5, NULL, 20.0]], day: 2);
		$this->createPayment($eSalePro, \payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID, 52.09);

		$this->createSalesOutside();

		$this->assertEquals([
			[
				'sale_id' => $eSalePrivate['document'],
				'invoice_id' => $eInvoice['number'],
				'customer_name' => $this->getCustomer()['name'],
				'type' => 'Particulier',
				'delivery_date' => '01/06/2012',
				'items' => 1,
				'shop' => 'Boutique du décor',
				'payment_method' => $this->getMethod(\payment\MethodLib::CASH)['name'],
				'amount_excluding_vat' => '4,61',
				'vat' => '0,25',
				'amount_including_vat' => '4,86',
			],
			// Un règlement qui n'est pas payé ne donne pas son mode
			[
				'sale_id' => $eSalePro['document'],
				'invoice_id' => '',
				'customer_name' => $this->getCustomerPro()['name'],
				'type' => 'Professionnel',
				'delivery_date' => '02/06/2012',
				'items' => 2,
				'shop' => '',
				'payment_method' => '',
				'amount_excluding_vat' => '48',
				'vat' => '4,09',
				'amount_including_vat' => '52,09',
			],
		], $this->getExportOfYear('exportSales'), 'les deux ventes livrées de l\'année, et elles seules');

	}

	/**
	 * Les ventes de la caisse sont déjà dans les articles et le total de leur marché : seul le marché est exporté, sans le
	 * produit qu'il a proposé et n'a pas vendu.
	 */
	public function testExportsCountAMarketOnce(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$eSaleMarket = $this->createMarket(['deliveredAt' => $this->getDeliveredAt(), 'preparationStatus' => Sale::DELIVERED]);
		$this->createItemPackaged($eSaleMarket, $this->getProduct(), 3.0, 2.7, NULL, 5.5);
		$this->createItemPackaged($eSaleMarket, $this->getProductOther(), 4.0, 2.5, NULL, 5.5);

		$this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 5.5]], properties: ['profile' => Sale::SALE_MARKET, 'marketParent' => $eSaleMarket]);

		// Le marché tient ses quantités et son total de ses ventes de caisse
		MarketLib::updateSaleMarket($eSaleMarket);

		$this->assertEquals([[$eSaleMarket['document'], '', '5,4']], array_map(fn(array $line) => [$line['sale_id'], $line['customer_name'], $line['amount_including_vat']], $this->getExportOfYear('exportSales')), 'le marché, sans sa vente de caisse');
		$this->assertEquals([[$eSaleMarket['document'], '2', '5,4']], array_map(fn(array $line) => [$line['sale_id'], $line['quantity'], $line['net_amount_including_vat']], $this->getExportOfYear('exportItems')), 'l\'article vendu au marché, sans celui de sa vente de caisse ni le produit invendu');

	}

	/** Export des factures : une ligne par facture générée de l'année, colonnes de TVA par taux rencontré. */
	public function testExportInvoices(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$eCustomerPro = $this->getCustomerPro();
		$eCustomerPro['siret'] = '00000001800010';
		$eCustomerPro['vatNumber'] = 'FR66000000018';
		CustomerLib::update($eCustomerPro, ['siret', 'vatNumber']);

		$eInvoicePro = $this->createInvoiceGenerated(
			$this->createSaleDelivered($eCustomerPro, [[$this->getProduct(), 2.0, 1.9, 10.0, 5.5], [$this->getProductOther(), 4.0, 2.5, NULL, 20.0]]),
			['dueDate' => self::YEAR.'-07-01']
		);
		$this->createPayment($eInvoicePro, \payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID, 52.09);

		$eInvoicePrivate = $this->createInvoiceGenerated($this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 5.5]], day: 2));
		$this->createPayment($eInvoicePrivate, \payment\MethodLib::CASH, \payment\Payment::PAID, 5.4);

		// Hors de l'export : la veille et le lendemain de l'année, une autre structure, une facture qui attend sa génération et une facture annulée
		$this->createInvoiceGenerated($this->createSaleOutside(['deliveredAt' => (self::YEAR - 1).'-12-31']));
		$this->createInvoiceGenerated($this->createSaleOutside(['deliveredAt' => (self::YEAR + 1).'-01-01']));
		// En base : l'export ne lit que la structure de la facture
		Invoice::model()->update($this->createInvoiceGenerated($this->createSaleOutside()), ['structure' => $this->getStructureOther()]);
		$this->createInvoiceConfirmed($this->createSaleOutside());

		$eInvoiceCanceled = $this->createInvoiceGenerated($this->createSaleOutside());
		InvoiceLib::updateStatus($eInvoiceCanceled, Invoice::CANCELED);
		$this->assertEquals([Invoice::CANCELED, Invoice::SUCCESS], array_values(InvoiceLib::getById($eInvoiceCanceled['id'])->extracts(['status', 'generation'])), 'la facture annulée garde sa génération');

		$this->assertEquals([
			[
				'invoice_number' => $eInvoicePro['number'],
				'customer_name' => $eCustomerPro['name'],
				'customer_siret' => '00000001800010',
				'customer_vat' => 'FR66000000018',
				'date' => '01/06/2012',
				'due_date' => '01/07/2012',
				'payment_method' => '',
				'payment_status' => 'not_paid',
				'amount_excluding_vat' => '48',
				'vat_5.5' => '2,09',
				'vat_20' => '2',
				'amount_including_vat' => '52,09',
				'url' => \Lime::getUrl().'/facture/'.$eInvoicePro['id'],
			],
			// Sa TVA reste sous son taux, et le taux qu'elle n'a pas est vide
			[
				'invoice_number' => $eInvoicePrivate['number'],
				'customer_name' => $this->getCustomer()['name'],
				'customer_siret' => NULL,
				'customer_vat' => NULL,
				'date' => '02/06/2012',
				'due_date' => '',
				'payment_method' => $this->getMethod(\payment\MethodLib::CASH)['name'],
				'payment_status' => 'paid',
				'amount_excluding_vat' => '5,12',
				'vat_5.5' => '0,28',
				'vat_20' => '',
				'amount_including_vat' => '5,4',
				'url' => \Lime::getUrl().'/facture/'.$eInvoicePrivate['id'],
			],
		], $this->getExportOfYear('exportInvoices'), 'les deux factures générées de l\'année, et elles seules');

	}

	/** Export des factures d'une structure sans TVA : un seul montant, sous son titre, et l'adresse de la facture sous le sien. */
	public function testExportInvoicesWithoutVat(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', FALSE);

		$eInvoice = $this->createInvoiceGenerated($this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 0.0]]));
		$this->assertFalse($eInvoice['hasVat'], 'précondition : la facture est sans TVA');

		$this->assertEquals([
			$this->getInvoiceLine($eInvoice, '01/06/2012', [
				'amount' => '5,4',
			]),
		], $this->getExportOfYear('exportInvoices'));

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', TRUE);

		$this->assertEquals([
			$this->getInvoiceLine($eInvoice, '01/06/2012', [
				'amount_excluding_vat' => '5,4',
				'vat_0' => '0',
				'amount_including_vat' => '5,4',
			]),
		], $this->getExportOfYear('exportInvoices'), 'la même année une fois la structure à la TVA');

	}

	/** Une structure passée en franchise exporte une année où elle facturait la TVA : la TVA de ces factures reste dans le fichier. */
	public function testExportInvoicesAfterLeavingVat(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		// Avant la configuration des ventes, que les autres tests prennent après celle de la structure : dans l'ordre inverse,
		// deux tests s'interbloquent.
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$eInvoiceVat = $this->createInvoiceGenerated($this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 5.5]]));
		$this->assertTrue($eInvoiceVat['hasVat'], 'précondition : la première facture porte la TVA');

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', FALSE);

		$eInvoice = $this->createInvoiceGenerated($this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 1.0, 3.0, NULL, 0.0]], day: 2));
		$this->assertFalse($eInvoice['hasVat'], 'précondition : la seconde est sans TVA');

		$this->assertEquals([
			$this->getInvoiceLine($eInvoiceVat, '01/06/2012', [
				'amount_excluding_vat' => '5,12',
				'vat_0' => '',
				'vat_5.5' => '0,28',
				'amount_including_vat' => '5,4',
			]),
			$this->getInvoiceLine($eInvoice, '02/06/2012', [
				'amount_excluding_vat' => '3',
				'vat_0' => '0',
				'vat_5.5' => '',
				'amount_including_vat' => '3',
			]),
		], $this->getExportOfYear('exportInvoices'));

	}

	/** La ligne d'une facture sans règlement du client du décor, avec les montants attendus. */
	private function getInvoiceLine(Invoice $eInvoice, string $date, array $amounts): array {

		return [
			'invoice_number' => $eInvoice['number'],
			'customer_name' => $this->getCustomer()['name'],
			'customer_siret' => NULL,
			'customer_vat' => NULL,
			'date' => $date,
			'due_date' => '',
			'payment_method' => '',
			'payment_status' => '',
			...$amounts,
			'url' => \Lime::getUrl().'/facture/'.$eInvoice['id'],
		];

	}

	/**
	 * Export des articles d'un lot de ventes (bons de livraison CSV) : référence et unité. Un prix se donne hors taxes et
	 * toutes taxes comprises, que la vente soit saisie dans l'une ou l'autre base.
	 */
	public function testExportItemsBySales(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$ePoint = $this->getPoint();
		$eProductReferenced = $this->createProductWithReference('Betterave référencée', 'BETT-01');

		$eSalePrivate = $this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 2.0, 2.7, NULL, 5.5], [$eProductReferenced, 0.125, 4.0, NULL, 20.0]], properties: ['shopPoint' => $ePoint]);
		$eSalePro = $this->createSaleDelivered($this->getCustomerPro(), [[$eProductReferenced, 2.0, 1.9, 10.0, 5.5]], day: 2);

		// La vente qui n'est pas demandée
		$this->createSaleDelivered($this->getCustomer(), [[$this->getProduct(), 7.0, 2.7, NULL, 5.5]]);

		$export = $this->getExport('selling/sale', 'downloadCsvCollection', 'POST', ['ids' => [(string)$eSalePrivate['id'], (string)$eSalePro['id']]]);

		// Le lot ne promet aucun ordre entre ses ventes ; les articles d'une vente, eux, sortent par leur nom
		usort($export, fn(array $line1, array $line2) => $line1['sale_id'] <=> $line2['sale_id']);

		$this->assertEquals([
			[
				'sale_id' => $eSalePrivate['document'],
				'customer_name' => $this->getCustomer()['name'],
				'delivery_date' => '01/06/2012',
				'delivery_point' => $ePoint['name'],
				'product' => 'Betterave référencée',
				'product_reference' => 'BETT-01',
				'quantity' => '0,125',
				'unit' => 'kg',
				'amount_excluding_vat' => '0,42',
				'vat' => '20',
				'amount_including_vat' => '0,5',
			],
			[
				'sale_id' => $eSalePrivate['document'],
				'customer_name' => $this->getCustomer()['name'],
				'delivery_date' => '01/06/2012',
				'delivery_point' => $ePoint['name'],
				'product' => 'Courgette du décor',
				'product_reference' => NULL,
				'quantity' => '2',
				'unit' => 'kg',
				'amount_excluding_vat' => '5,12',
				'vat' => '5,5',
				'amount_including_vat' => '5,4',
			],
			[
				'sale_id' => $eSalePro['document'],
				'customer_name' => $this->getCustomerPro()['name'],
				'delivery_date' => '02/06/2012',
				'delivery_point' => '',
				'product' => 'Betterave référencée',
				'product_reference' => 'BETT-01',
				'quantity' => '20',
				'unit' => 'kg',
				'amount_excluding_vat' => '38',
				'vat' => '5,5',
				'amount_including_vat' => '40,09',
			],
		], $export, 'les articles des deux ventes demandées, et eux seuls');

	}

	/**
	 * Import des prix : produit, offre de catalogue, client et groupe, par référence, avec leur remise. Une ligne qui nomme
	 * deux clients, deux groupes ou deux catalogues écrit chez les deux.
	 */
	public function testImportPrices(): void {

		$eProduct = $this->createProductWithReference('Import prix', 'PRIX-01');

		// Une remise en cours, que la ligne sans remise du fichier doit lever
		$eProduct['proPriceInitial'] = 2.2;
		\product\ProductLib::update($eProduct, ['proPriceInitial']);
		$this->assertEquals(2.2, \product\ProductLib::getById($eProduct['id'])['proPriceInitial'], 'le prix de professionnel est déjà remisé');

		$eCustomer = $this->getCustomer();
		$eCustomerOther = $this->getCustomerOther();
		$eCustomerGroup = $this->getCustomerGroup();
		$eCustomerGroupOther = $this->createCustomerGroup(CustomerGroup::PRIVATE);

		$eCatalog = $this->createCatalog();
		$eCatalogOther = $this->createCatalog();
		$eOffer = $this->createOffer($eCatalog, $eProduct);
		$eOfferOther = $this->createOffer($eCatalogOther, $eProduct);

		$this->uploadPrices([
			['PRIX-01', 'product', 'private', '3,5', '3,2'],
			['PRIX-01', 'product', 'pro', '2,4', ''],
			['PRIX-01', 'catalog', $eCatalog['name'].', '.$eCatalogOther['name'], '2,9', '2,6'],
			['PRIX-01', 'customer', $eCustomer['number'].', '.$eCustomerOther['number'], '2,8', '2,5'],
			['PRIX-01', 'group', $eCustomerGroup['name'].', '.$eCustomerGroupOther['name'], '2,7', '2,4'],
			['PRIX-01', 'catalog', $eCatalog['name'], '2,9', ''],
			['PRIX-01', 'customer', $eCustomer['number'], '2,8', ''],
		]);

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&created', $this->createPrices(), 'la page importe le fichier');

		$this->assertEquals([
			'privatePrice' => 3.2,
			'privatePriceInitial' => 3.5,
			'proPrice' => 2.4,
			'proPriceInitial' => NULL,
		], \product\ProductLib::getById($eProduct['id'])->extracts(['privatePrice', 'privatePriceInitial', 'proPrice', 'proPriceInitial']), 'les prix du produit');

		$this->assertEquals([[\catalog\Offer::OFFER, 2.9, NULL], [\catalog\Offer::OFFER, 2.6, 2.9]], [
			array_values(\catalog\OfferLib::getById($eOffer['id'])->extracts(['priceSource', 'price', 'priceInitial'])),
			array_values(\catalog\OfferLib::getById($eOfferOther['id'])->extracts(['priceSource', 'price', 'priceInitial'])),
		], 'l\'offre de chaque catalogue porte son propre prix, la première sans sa remise');

		$this->assertGrid([
			'client '.$eCustomer['id'] => [2.8, NULL],
			'client '.$eCustomerOther['id'] => [2.5, 2.8],
			'groupe '.$eCustomerGroup['id'] => [2.4, 2.7],
			'groupe '.$eCustomerGroupOther['id'] => [2.4, 2.7],
		], $eProduct, 'chaque client et chaque groupe a son prix, le premier client sans sa remise');

		$this->assertEquals(NULL, CsvLib::getPrices($this->eStructure), 'le fichier consommé disparait');

	}

	/**
	 * Une structure qui saisit ses prix de professionnel toutes taxes comprises les lit ainsi dans le fichier, et ils
	 * s'enregistrent hors taxes : 3 € à 5,5 % font 2,8436 €. Un prix de particulier s'écrit tel quel.
	 */
	public function testImportPricesFollowsTheInputSetting(): void {

		\product\ConfigurationLib::updateProperties($this->eStructure, ['proPriceInput' => \product\Configuration::INCLUDING]);

		$eProduct = $this->createProductWithReference('Import prix', 'PRIX-01');
		$eCustomer = $this->getCustomer();
		$eCustomerPro = $this->getCustomerPro();
		$eCustomerGroup = $this->getCustomerGroup();
		$eCustomerGroupPro = $this->createCustomerGroup(CustomerGroup::PRO);
		$eCatalog = $this->createCatalog();
		$eCatalogPro = $this->createCatalog(\catalog\Catalog::PRO);
		$eOffer = $this->createOffer($eCatalog, $eProduct);
		$eOfferPro = $this->createOffer($eCatalogPro, $eProduct);

		$this->uploadPrices([
			['PRIX-01', 'product', 'private', '3,3', ''],
			['PRIX-01', 'product', 'pro', '3', '2,5'],
			['PRIX-01', 'catalog', $eCatalogPro['name'].', '.$eCatalog['name'], '3', '2,5'],
			['PRIX-01', 'customer', $eCustomerPro['number'].', '.$eCustomer['number'], '3', '2,5'],
			['PRIX-01', 'group', $eCustomerGroupPro['name'].', '.$eCustomerGroup['name'], '3', '2,5'],
		]);

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&created', $this->createPrices(), 'la page importe le fichier');

		$this->assertEquals([
			'privatePrice' => 3.3,
			'proPrice' => 2.3697,
			'proPriceInitial' => 2.8436,
		], \product\ProductLib::getById($eProduct['id'])->extracts(['privatePrice', 'proPrice', 'proPriceInitial']), 'seuls les prix de professionnel du produit se convertissent');
		$this->assertEquals([[2.3697, 2.8436], [2.5, 3.0]], [
			array_values(\catalog\OfferLib::getById($eOfferPro['id'])->extracts(['price', 'priceInitial'])),
			array_values(\catalog\OfferLib::getById($eOffer['id'])->extracts(['price', 'priceInitial'])),
		], 'seule l\'offre du catalogue de professionnels se convertit');
		$this->assertGrid([
			'client '.$eCustomerPro['id'] => [2.3697, 2.8436],
			'client '.$eCustomer['id'] => [2.5, 3.0],
			'groupe '.$eCustomerGroupPro['id'] => [2.3697, 2.8436],
			'groupe '.$eCustomerGroup['id'] => [2.5, 3.0],
		], $eProduct, 'seuls le client et le groupe professionnels ont un prix hors taxes');

	}

	/**
	 * Les refus : référence inconnue, cible manquante, prix de particulier sur un produit de professionnel, groupe inconnu.
	 * Une seule ligne refusée arrête tout le fichier, les bonnes lignes qui la précèdent comprises. Un catalogue qui ne
	 * vend pas le produit n'est qu'un avertissement.
	 */
	public function testImportPricesWritesNothingWhenALineIsRefused(): void {

		$eProduct = $this->createProductWithReference('Import prix', 'PRIX-01');
		$eProductPro = $this->createProductWithReference('Import prix pro', 'PRIX-02', private: FALSE);
		$eCatalog = $this->createCatalog();

		$linesAccepted = [
			['PRIX-01', 'product', 'private', '9,9', ''],
			['PRIX-02', 'catalog', $eCatalog['name'], '1', ''],
			['PRIX-02', 'product', 'pro', '8,8', ''],
		];

		$this->uploadPrices([
			...$linesAccepted,
			['INCONNUE', 'product', 'private', '1', ''],
			['PRIX-01', 'product', '', '1', ''],
			['PRIX-02', 'product', 'private', '1', ''],
			['PRIX-01', 'group', 'Groupe inconnu', '1', ''],
		]);

		$preview = $this->getPreview();

		$this->assertEquals([
			[[], []],
			[[], ['catalogNotFound']],
			[[], []],
			[['referenceError'], []],
			[['privateProError'], []],
			[['productPrivateIncompatible'], []],
			[['groupError'], []],
		], array_map(fn(array $line) => [$line['errors'], $line['warnings']], $preview['import'] ?? []), 'chaque ligne porte son refus ou son avertissement');
		$this->assertEquals([['INCONNUE'], ['Groupe inconnu'], 4], [$preview['errorsGlobal']['products'] ?? NULL, $preview['errorsGlobal']['groups'] ?? NULL, $preview['errorsCount'] ?? NULL], 'l\'aperçu nomme ce qu\'il n\'a pas trouvé');

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'], $this->createPrices(), 'la page revient à l\'aperçu sans rien annoncer');
		$this->assertEquals([[3.0, 2.0], [NULL, 2.0]], [$this->getProductPrices($eProduct), $this->getProductPrices($eProductPro)], 'aucun prix n\'est écrit, pas même celui des bonnes lignes');
		$this->assertEquals(7, count($this->getPreview()['import'] ?? []), 'le fichier reste déposé');

		$this->uploadPrices($linesAccepted);

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&created', $this->createPrices(), 'les mêmes lignes sans les refus s\'importent');
		$this->assertEquals([[9.9, 2.0], [NULL, 8.8]], [$this->getProductPrices($eProduct), $this->getProductPrices($eProductPro)], 'l\'avertissement n\'arrête pas la ligne qui le suit');

	}

	/**
	 * Un prix se lit comme le tableur l'écrit, séparateur de milliers et symbole monétaire compris. Celui qui ne se lit
	 * pas, ou que la colonne de sa cible refuse, est nommé dans l'aperçu au lieu de s'écrire à zéro ou tronqué.
	 */
	public function testImportPricesReadsOrRefusesEveryPrice(): void {

		$eProduct = $this->createProductWithReference('Import nombre', 'NOMBRE-01');
		$eCustomerGroup = $this->createCustomerGroup(Customer::PRIVATE);

		$read = [
			'12,5' => 12.5,
			'0' => 0.0,
			'1 234,50' => 1234.5,
			"1\u{202F}234,5678" => 1234.5678,
			"12,00\u{A0}€" => 12.0,
			'1234.5' => 1234.5,
		];

		foreach($read as $text => $price) {

			$this->uploadPrices([['NOMBRE-01', 'product', 'private', (string)$text, '']]);

			$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&created', $this->createPrices(), 'le prix '.$text.' s\'importe');
			$this->assertEquals([$price, 2.0], $this->getProductPrices($eProduct), 'le prix '.$text.' s\'écrit en entier');

		}

		foreach([
			['product', 'private', 'abc', ''],
			['product', 'private', '1.234,50', ''],
			['product', 'private', '12 € le kilo', ''],
			['product', 'private', '99999999', ''],
			['product', 'private', '12', 'gratuit'],
			['group', $eCustomerGroup['name'], '-5', ''],
		] as [$type, $target, $price, $priceDiscount]) {

			$this->uploadPrices([['NOMBRE-01', $type, $target, $price, $priceDiscount]]);

			$this->assertEquals([['priceError']], array_column($this->getPreview()['import'] ?? [], 'errors'), 'le prix '.$price.' '.$priceDiscount.' est refusé');
			$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'], $this->createPrices(), 'le prix '.$price.' '.$priceDiscount.' ne s\'importe pas');

		}

		$this->assertEquals([1234.5, 2.0], $this->getProductPrices($eProduct), 'un prix refusé laisse le dernier prix importé');

		$this->uploadPrices([['NOMBRE-01', 'product', 'private', '', '']]);

		$this->assertEquals([['priceMissing']], array_column($this->getPreview()['import'] ?? [], 'errors'), 'une case vide se dit absente');

	}

	/**
	 * Une variante en prix commun n'a pas de prix à elle, ni sur sa fiche ni dans un catalogue : l'annoncer importé sans
	 * l'écrire, ou l'écrire sur la seule variante, serait faux. La même variante à prix propre s'importe.
	 */
	public function testImportPricesRefusesAVariantThatSharesTheFamilyPrice(): void {

		$eCatalog = $this->createCatalog();
		$variants = [];

		foreach(['COMMUN' => \product\Product::SHARED, 'PROPRE' => \product\Product::VARIANT] as $reference => $priceMode) {

			$fw = new \FailWatch();

			$eProduct = $this->createProductWithReference('Import '.$reference, $reference);
			\product\VariantLib::enable(\product\ProductLib::getById($eProduct['id']), $priceMode);

			\catalog\OfferLib::createCollection($eCatalog, \catalog\OfferLib::prepareCollection(
				$eCatalog, \product\ProductLib::getForType($this->eStructure, $eCatalog['type']), [$eProduct['id']], ['price' => ['3']]
			));

			$this->assertTrue($fw->ok(), json_encode($fw->get()));

			$variants[$reference] = $eProduct;

		}

		$this->uploadPrices([
			['COMMUN', 'product', 'private', '9', ''],
			['COMMUN', 'product', 'pro', '8', ''],
			['COMMUN', 'catalog', $eCatalog['name'], '7', ''],
			['PROPRE', 'product', 'private', '9', ''],
			['PROPRE', 'product', 'pro', '8', ''],
			['PROPRE', 'catalog', $eCatalog['name'], '7', ''],
		]);

		$this->assertEquals([['priceShared'], ['priceShared'], ['priceShared'], [], [], []], array_column($this->getPreview()['import'] ?? [], 'errors'), 'seule la variante en prix commun est refusée');
		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'], $this->createPrices(), 'la page revient à l\'aperçu sans rien annoncer');

		$this->uploadPrices([['PROPRE', 'product', 'private', '9', ''], ['PROPRE', 'product', 'pro', '8', '']]);

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&created', $this->createPrices(), 'la variante à prix propre s\'importe');
		$this->assertEquals([9.0, 8.0], $this->getProductPrices($variants['PROPRE']), 'ses deux prix sont écrits');

	}

	/**
	 * Une panne au milieu de l'écriture : le premier prix, déjà posé, reste dans une transaction que rien ne valide, et le
	 * fichier reste déposé. Le prix hors bornes glissé dans l'aperçu déjà jugé tient lieu de cette panne.
	 */
	public function testImportPricesWritesEverythingOrNothing(): void {

		$this->createProductWithReference('Import tout ou rien', 'TOUT-01');
		$this->createProductWithReference('Import tout ou rien', 'TOUT-02');

		$this->uploadPrices([['TOUT-01', 'product', 'private', '9', ''], ['TOUT-02', 'product', 'private', '8', '']]);

		$import = $this->getPreview()['import'] ?? [];

		if($this->assertDecorPresent(count($import) === 2, 'l\'aperçu porte les deux lignes') === FALSE) {
			return;
		}

		$import[1]['price'] = 99999999.0;

		$stack = max(array_column(\ModuleModel::getTransactionStates(), 'stack'));
		$exception = NULL;

		try {
			CsvLib::importPrices($this->eStructure, $import);
		} catch(\ModuleException $e) {
			$exception = $e;
		}

		$this->assertTrue($exception !== NULL, 'la seconde ligne interrompt l\'import');
		$this->assertEquals($stack + 2, max(array_column(\ModuleModel::getTransactionStates(), 'stack')), 'la transaction de l\'import reste ouverte, sous celle du produit interrompu');
		$this->assertEquals(2, count($this->getPreview()['import'] ?? []), 'le fichier reste déposé');

		// Ce que l'import a laissé ouvert se referme, jamais la transaction de setUp() : la valider écrirait le décor en base
		while(max(array_column(\ModuleModel::getTransactionStates(), 'stack')) > $stack) {
			\product\Product::model()->commit();
		}

	}

	/**
	 * Le fichier tel qu'un tableur l'enregistre : marque d'ordre des octets, point-virgule, décimale à virgule, fins de
	 * ligne de Windows et ligne vide gardée au milieu. L'aperçu en rend chaque ligne, et aucun prix ne s'écrit encore.
	 */
	public function testImportPricesReadsASpreadsheetFile(): void {

		// Redis n'est pas transactionnel : un passage interrompu y laisserait son fichier
		CsvLib::resetPrices($this->eStructure);

		$eProduct = $this->createProductWithReference('Aperçu prix', 'PRIX-01');
		$eProductOther = $this->createProductWithReference('Aperçu second prix', 'PRIX-02');

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'].'&error=main\csvSource', $this->dropPrices("reference;type;price\r\nPRIX-01;product;3,5"), 'un fichier sans la colonne « target » est refusé, et la page dit pourquoi');
		$this->assertEquals(NULL, $this->getPreview(), 'rien n\'est déposé');

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'], $this->dropPrices(
			"\xEF\xBB\xBFreference;type;target;price;price_discount\r\n".
			"PRIX-01;product;private;3,5;3,2\r\n".
			";;;;\r\n".
			"PRIX-02;product;pro;0,1234;\r\n"
		), 'la page mène à l\'aperçu, sans erreur');

		$this->assertEquals([3.0, 2.0], $this->getProductPrices($eProduct), 'déposer le fichier n\'écrit pas les prix du premier produit');
		$this->assertEquals([3.0, 2.0], $this->getProductPrices($eProductOther), 'ni ceux du second');

		$preview = $this->getPreview();

		if($this->assertTrue($preview !== NULL, 'le fichier est déposé') === FALSE) {
			return;
		}

		$this->assertEquals([
			['PRIX-01', 'product', ['private'], 3.5, 3.2, []],
			['PRIX-02', 'product', ['pro'], 0.1234, NULL, []],
		], array_map(fn(array $line) => [$line['reference'], $line['type'], $line['target'], $line['price'], $line['price_discount'], $line['errors']], $preview['import']), 'les deux lignes de prix, sans la ligne vide');
		$this->assertEquals([$eProduct['id'], $eProductOther['id']], array_map(fn(array $line) => $line['formatted']['product']['id'], $preview['import']), 'chacune rattachée à son produit');

	}

	/** Une facture confirmée sur une vente du décor, qui attend sa génération. */
	private function createInvoiceConfirmed(Sale $eSale, array $properties = []): Invoice {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge($properties + [
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		InvoiceLib::create($eInvoice);

		return InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * Une facture générée sur une vente du décor.
	 *
	 * Le produit passe par `InvoiceLib::generate()`, qui fabrique le PDF et valide sa propre
	 * transaction : dans un test elle romprait l'isolation. Le numéro et les deux colonnes que
	 * l'export filtre se posent donc par le Lib, comme `generate()` le fait.
	 */
	private function createInvoiceGenerated(Sale $eSale, array $properties = []): Invoice {

		$eInvoice = $this->createInvoiceConfirmed($eSale, $properties);

		InvoiceLib::associateDocument($eInvoice);

		$eInvoice['oldStatus'] = $eInvoice['status'];
		$eInvoice['status'] = Invoice::GENERATED;
		$eInvoice['generation'] = Invoice::SUCCESS;

		InvoiceLib::update($eInvoice, ['status', 'generation']);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->assertTrue($eInvoice['number'] !== NULL, 'la facture générée porte un numéro');

		return $eInvoice;

	}

	private function createCatalog(string $type = \catalog\Catalog::PRIVATE): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure, 'name' => 'Catalogue prix '.uniqid(), 'type' => $type, 'availability' => \catalog\Catalog::CUSTOM]);
		\catalog\CatalogLib::create($eCatalog);

		// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	/** Une offre du catalogue qui suit encore le prix du produit. */
	private function createOffer(\catalog\Catalog $eCatalog, \product\Product $eProduct): \catalog\Offer {

		$price = ($eCatalog['type'] === \catalog\Catalog::PRO) ? $eProduct['proPrice'] : $eProduct['privatePrice'];

		$eOffer = new \catalog\Offer(['structure' => $this->eStructure, 'type' => $eCatalog['type'], 'catalog' => $eCatalog, 'product' => $eProduct, 'price' => $price, 'priceInitial' => NULL]);
		\catalog\OfferLib::create($eOffer);

		$this->assertEquals(\catalog\Offer::PRODUCT, \catalog\OfferLib::getById($eOffer['id'])['priceSource'], 'l\'offre nait au prix du produit');

		return $eOffer;

	}

	private function createCustomerGroup(string $type): CustomerGroup {

		$eCustomerGroup = new CustomerGroup(['structure' => $this->eStructure, 'name' => 'Groupe prix '.uniqid(), 'type' => $type]);
		CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** Les prix personnalisés d'un produit, relus en base : le prix et le prix avant remise de chaque client et de chaque groupe. */
	private function assertGrid(array $gridExpected, \product\Product $eProduct, string $message): void {

		$grid = GridLib::getByProduct($eProduct)->makeArray(function(Grid $eGrid, ?string &$key): array {
			$key = $eGrid['customer']->notEmpty() ? 'client '.$eGrid['customer']['id'] : 'groupe '.$eGrid['group']['id'];
			return [$eGrid['price'], $eGrid['priceInitial']];
		});

		// La lecture trie par nom de client, et un groupe n'en a pas
		ksort($grid);
		ksort($gridExpected);

		$this->assertEquals($gridExpected, $grid, $message);

	}

	/** Le prix de particulier et le prix de professionnel d'un produit, relus en base. */
	private function getProductPrices(\product\Product $eProduct): array {
		return array_values(\product\ProductLib::getById($eProduct['id'])->extracts(['privatePrice', 'proPrice']));
	}

	private function createProductWithReference(string $name, string $reference, bool $private = TRUE): \product\Product {

		return $this->createProduct($name, [
			'reference' => $reference,
			'private' => $private,
			'privatePrice' => $private ? 3.0 : NULL,
			'pro' => TRUE,
			'proPrice' => 2.0,
		]);

	}

	/** Les lignes d'un fichier de prix, déposées sous leur ligne de titres. */
	private function uploadPrices(array $lines): void {

		$content = implode("\r\n", array_map(fn(array $line) => implode(';', $line), [['reference', 'type', 'target', 'price', 'price_discount'], ...$lines]));

		$this->assertEquals('/selling/csv:importPrices?id='.$this->eStructure['id'], $this->dropPrices($content), 'le fichier du cas est accepté');

	}

	/** Dépose le fichier par la page, et rend l'adresse où elle mène. */
	private function dropPrices(string $content): string {

		\Upload::simulate('csv', $content, 'prix.csv');

		return $this->postPrices('doImportPrices');

	}

	/** Importe par la page le fichier déposé, et rend l'adresse où elle mène. */
	private function createPrices(): string {
		return $this->postPrices('doCreatePrices');
	}

	private function postPrices(string $name): string {

		$thrown = $this->replayPage('selling/csv', $name, 'POST', $this->getAdmin(), ['id' => (string)$this->eStructure['id']]);

		return ($thrown instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown) : $this->describeThrown($thrown);

	}

	/** Ce que l'aperçu montre du fichier déposé, NULL quand il n'y en a pas : la page rend alors le formulaire de dépôt. */
	private function getPreview(): ?array {

		$thrown = $this->replayPage('selling/csv', 'importPrices', 'GET', $this->getAdmin(), ['id' => (string)$this->eStructure['id']]);

		if($thrown instanceof \ViewAction === FALSE) {
			$this->assertFail('l\'aperçu s\'ouvre ('.$this->describeThrown($thrown).')');
			return NULL;
		}

		$preview = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->data;

		$this->assertEquals($preview === NULL ? NULL : ':importPriceFile', new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown), 'la page montre l\'aperçu d\'un fichier déposé, le formulaire de dépôt sinon');

		return $preview;

	}

}
?>

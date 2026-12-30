<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les exports de ventes d'une structure sortie de la TVA. Une année où des ventes en portent garde ses colonnes de TVA et de
 * montant toutes taxes comprises, comme l'export des factures (`CsvExport::testExportInvoicesAfterLeavingVat()`), et une
 * année où aucune vente n'en porte n'a qu'un montant.
 *
 * Quatre fichiers, chacun lu par sa page, ses lignes sous leurs titres : les ventes et les articles d'une année, une
 * sélection de ventes, et les ventes d'une livraison de boutique.
 *
 * L'année des ventes est révolue et antérieure au produit : l'export ne contient que celles du cas.
 *
 * Lancement : dev/test package=selling file=ExportAfterVatExit
 */
class ExportAfterVatExitTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	private const YEAR = 2012;

	/** Les titres des montants, avec ou sans TVA, des quatre fichiers. */
	private const AMOUNTS = ['amount', 'amount_excluding_vat', 'vat', 'amount_including_vat', 'net_amount', 'net_amount_excluding_vat', 'net_amount_including_vat'];

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Avant la configuration des ventes, que les autres tests prennent après celle de la structure : dans l'ordre inverse,
		// deux tests s'interbloquent
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$this->setHasVat(TRUE);

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Une vente à la TVA, puis une vente après la sortie : l'année garde ses colonnes, et la seconde vente y est sans TVA. */
	public function testAYearSoldWithVatKeepsItsColumns(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$this->createSaleWithVat();
		$this->setHasVat(FALSE);
		$this->createSaleWithoutVat();

		$this->assertEquals([
			['amount_excluding_vat' => '100', 'vat' => '5,5', 'amount_including_vat' => '105,5'],
			['amount_excluding_vat' => '3', 'vat' => '0', 'amount_including_vat' => '3'],
		], $this->getExportOfYear('exportSales'), 'les ventes de l\'année');

		// La colonne `vat` des articles est leur taux
		$this->assertEquals([
			['amount' => '100', 'vat' => '5,5', 'net_amount_excluding_vat' => '100', 'net_amount_including_vat' => '105,5'],
			['amount' => '3', 'vat' => '0', 'net_amount_excluding_vat' => '3', 'net_amount_including_vat' => '3'],
		], $this->getExportOfYear('exportItems'), 'les articles de l\'année');

	}

	/** Une année entière après la sortie n'a qu'un montant, même quand l'année d'avant porte de la TVA. Redevenue redevable, la structure a ses colonnes partout. */
	public function testAYearSoldWithoutVatHasOneAmount(): void {

		if($this->assertYearIsEmpty() === FALSE) {
			return;
		}

		$this->createSaleWithVat((self::YEAR - 1).'-12-31');
		$this->setHasVat(FALSE);
		$this->createSaleWithoutVat();

		$this->assertEquals([['amount' => '3']], $this->getExportOfYear('exportSales'), 'les ventes d\'une année sans TVA');
		$this->assertEquals([['amount' => '3', 'net_amount' => '3']], $this->getExportOfYear('exportItems'), 'les articles d\'une année sans TVA');

		$this->setHasVat(TRUE);

		$this->assertEquals([['amount_excluding_vat' => '3', 'vat' => '0', 'amount_including_vat' => '3']], $this->getExportOfYear('exportSales'), 'les ventes, la structure de nouveau redevable');
		$this->assertEquals([['amount' => '3', 'vat' => '0', 'net_amount_excluding_vat' => '3', 'net_amount_including_vat' => '3']], $this->getExportOfYear('exportItems'), 'les articles, la structure de nouveau redevable');

	}

	/** Une sélection de ventes garde ses colonnes dès qu'une vente choisie porte de la TVA. */
	public function testASelectionFollowsItsSales(): void {

		$eSaleWithVat = $this->createSaleWithVat();
		$this->setHasVat(FALSE);
		$eSaleWithoutVat = $this->createSaleWithoutVat();

		$getSelection = fn(Sale ...$sales): array => $this->getExport('selling/sale', 'downloadCsvCollection', 'POST', ['ids' => array_map(fn(Sale $eSale) => (string)$eSale['id'], $sales)]);

		$this->assertEquals([
			['amount_excluding_vat' => '100', 'vat' => '5,5', 'amount_including_vat' => '105,5'],
			['amount_excluding_vat' => '3', 'vat' => '0', 'amount_including_vat' => '3'],
		], $getSelection($eSaleWithVat, $eSaleWithoutVat), 'les deux ventes');

		$this->assertEquals([['amount' => '3']], $getSelection($eSaleWithoutVat), 'la vente sans TVA seule');

	}

	/** Les ventes d'une livraison de boutique, préparée avant la sortie ou après. */
	public function testADeliveryOfAShopFollowsItsSales(): void {

		$eDateWithVat = $this->createDate(self::YEAR.'-06-01');
		$eDateWithoutVat = $this->createDate(self::YEAR.'-06-08');

		$this->createSaleOnDate($eDateWithVat, 105.5, 5.5);
		$this->setHasVat(FALSE);
		$this->createSaleOnDate($eDateWithoutVat, 3.0, 0.0);

		$this->assertEquals([['amount_excluding_vat' => '100', 'vat' => '5,5', 'amount_including_vat' => '105,5']], $this->getExport('shop/date', 'downloadCsv', 'GET', ['id' => (string)$eDateWithVat['id']]), 'la livraison vendue avec TVA');
		$this->assertEquals([['amount' => '3']], $this->getExport('shop/date', 'downloadCsv', 'GET', ['id' => (string)$eDateWithoutVat['id']]), 'la livraison vendue sans TVA');

	}

	/** Le réglage du jour, le seul que lisent les exports. */
	private function setHasVat(bool $hasVat): void {
		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat);
	}

	/** 100,00 hors taxe à un professionnel, au taux de 5,5 %. */
	private function createSaleWithVat(string $deliveredAt = self::YEAR.'-06-01'): Sale {
		return $this->createSaleOfAmount($this->getCustomerPro(), 100.0, 5.5, ['deliveredAt' => $deliveredAt, 'taxes' => Sale::EXCLUDING]);
	}

	private function createSaleWithoutVat(): Sale {
		return $this->createSaleOfAmount($this->getCustomer(), 3.0, 0.0, ['deliveredAt' => self::YEAR.'-06-02']);
	}

	private function createSaleOnDate(\shop\Date $eDate, float $amount, float $vatRate): Sale {
		return $this->createSaleOfAmount($this->getCustomer(), $amount, $vatRate, ['deliveredAt' => $eDate['deliveryDate'], 'shop' => $eDate['shop'], 'shopDate' => $eDate]);
	}

	/** Une vente livrée d'un seul article, posté comme par le formulaire avec son taux, que le décor ne laisse pas choisir. */
	private function createSaleOfAmount(Customer $eCustomer, float $amount, float $vatRate, array $properties): Sale {

		$eSale = $this->createSale($eCustomer, $properties);

		$this->assertEquals($vatRate > 0.0, $eSale['hasVat'], 'témoin : la TVA de la vente de '.$amount);

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($eSale, array_map(fn(mixed $value) => [$value], [
			'product' => $this->getProduct()['id'],
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $this->getProduct()['name'],
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $amount,
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $vatRate,
		]), TRUE);

		$this->assertTrue($fw->ok(), 'article de la vente refusé : '.json_encode($fw->get()));

		ItemLib::createCollection($eSale, $cItem);

		return SaleLib::getById($eSale['id']);

	}

	private function createDate(string $deliveryDate): \shop\Date {

		$eDate = new \shop\Date([
			'shop' => $this->getShop(),
			'type' => \shop\Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => \shop\Date::ACTIVE,
			'orderStartAt' => date('Y-m-d 00:00:00', strtotime($deliveryDate.' - 4 DAY')),
			'orderEndAt' => date('Y-m-d 00:00:00', strtotime($deliveryDate.' - 1 DAY')),
			'deliveryDate' => $deliveryDate,
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog',
		]);

		\shop\DateLib::create($eDate);

		return $eDate;

	}

	private function getExportOfYear(string $name): array {
		return $this->getExport('selling/csv', $name, 'GET', ['id' => (string)$this->eStructure['id'], 'year' => (string)self::YEAR]);
	}

	/** Les montants d'un export tel que sa page le rend, chaque ligne sous les titres de la première, dans l'ordre des ventes. */
	private function getExport(string $request, string $name, string $method, array $input): array {

		$thrown = $this->replayPage($request, $name, $method, $this->getAdmin(), $input);

		if($thrown instanceof \CsvAction === FALSE) {
			$this->assertFail('la page '.$request.':'.$name.' rend le fichier, lu : '.$this->describeThrown($thrown));
			return [];
		}

		$lines = new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($thrown);
		$header = array_shift($lines);

		$export = [];

		foreach($lines as $line) {

			if($this->assertEquals(count($header), count($line), $request.':'.$name.' : autant de colonnes que de titres') === FALSE) {
				return [];
			}

			$export[] = array_combine($header, $line);

		}

		// Une sélection ne promet aucun ordre entre ses ventes
		usort($export, fn(array $line1, array $line2) => $line1['sale_id'] <=> $line2['sale_id']);

		return array_map(fn(array $line) => array_intersect_key($line, array_flip(self::AMOUNTS)), $export);

	}

	/** Aucune vente de l'année avant celles du cas, sur les deux que lit la classe. */
	private function assertYearIsEmpty(): bool {

		return $this->assertEquals(
			0,
			Sale::model()
				->whereStructure($this->eStructure)
				->whereDeliveredAt('BETWEEN', new \Sql('"'.(self::YEAR - 1).'-01-01" AND "'.self::YEAR.'-12-31"'))
				->count(),
			'aucune vente de la structure en '.(self::YEAR - 1).' ni en '.self::YEAR
		);

	}

}
?>

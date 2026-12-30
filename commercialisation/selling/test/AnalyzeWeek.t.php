<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * L'analyse des ventes par semaine (`AnalyzeLib::getStructureWeeks()` et le filtre `week` des autres tableaux). Une
 * semaine va du lundi au dimanche et appartient à l'année de son jeudi : elle ne se coupe pas au 31 décembre, et la 53e
 * de 2026 a sa colonne au graphique.
 *
 * Monté sur F1, qui n'a aucune vente : le test l'établit avant de poser les siennes, si bien que les attendus sont
 * absolus.
 *
 * Lancement : dev/test package=selling file=AnalyzeWeek
 */
class AnalyzeWeekTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	private \structure\Structure $eStructure;

	private Customer $eCustomer;

	private \plant\Plant $ePlant;
	private \product\Product $eProduct;
	private \product\Unit $eUnit;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->eStructure->empty()) {
			throw new \Exception('Structure de référence #'.self::STRUCTURE.' introuvable : monte le décor par dev/test package=structure file=Fixture');
		}

	}

	/**
	 * Sans build() : le formulaire client demanderait un pays de facturation et refuserait un nom fabriqué, et le
	 * formulaire produit jugerait une saisie que le test fixe ; rien de cela n'entre dans les ventes lues.
	 */
	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

		$this->ePlant = \plant\Plant::model()
			->select('id')
			->whereStructure($this->eStructure)
			->get();

		$this->eUnit = \product\UnitLib::getOneByStructure($this->eStructure, 'kg');

		$this->eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'name' => 'Ai semaine '.uniqid(),
			'firstName' => 'Ai',
			'lastName' => 'Semaine',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR')
		]);

		Customer::model()->insert($this->eCustomer);

		$this->eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'status' => \product\Product::ACTIVE,
			'profile' => \product\Product::PLANT,
			'name' => 'Espèce de la semaine '.uniqid(),
			'unit' => $this->eUnit,
			'plant' => $this->ePlant,
			'duplicateOf' => new \product\Product(),
			'vat' => (int)array_search(5.5, \product\ProductSetting::getVatRates($this->eStructure)),
			'organic' => \product\Product::NO,
			'qualities' => new \Set([]),
			'private' => TRUE,
			'privatePrice' => 3.0,
			'pro' => TRUE,
			'proPrice' => 2.0,
		]);

		\product\ProductLib::create($this->eProduct);

	}

	/** Chaque vente tombe dans une semaine et une seule, et chaque semaine se lit entière. */
	public function testWeeksAreWhole(): void {

		if($this->deliverAroundNewYears() === FALSE) {
			return;
		}

		$getWeeks = fn(int $year) => AnalyzeLib::getStructureWeeks($this->eStructure, $year, new \Search())->getColumn('turnover', 'week');

		$this->assertEquals([52 => 3200.0], $getWeeks(2025), 'la 52e semaine de 2025 finit le 28 décembre');
		$this->assertEquals([53 => 700.0, 52 => 10.0, 1 => 1600.0], $getWeeks(2026), 'la première semaine de 2026 commence le 29 décembre 2025, la 53e finit le 3 janvier 2027');
		$this->assertEquals([1 => 800.0], $getWeeks(2027), 'la première semaine de 2027 commence le 4 janvier');

	}

	/** Le filtre par semaine rend les mêmes ventes dans chaque tableau, des deux côtés du 1er janvier. */
	public function testFilterReadsTheWholeWeek(): void {

		if($this->deliverAroundNewYears() === FALSE) {
			return;
		}

		$search = fn() => new \Search();

		foreach([
			[2026, '2026-W53', 700.0],
			[2026, '2026-W01', 1600.0],
			[2027, '2027-W01', 800.0],
			[2026, '2026-W52', 10.0]
		] as [$year, $week, $expected]) {

			$this->assertEquals($expected, AnalyzeLib::getStructureProducts($this->eStructure, $year, NULL, $week, $search())->sum('turnover'), 'produits, '.$week);
			$this->assertEquals($expected, AnalyzeLib::getStructurePlants($this->eStructure, $year, NULL, $week, $search())->sum('turnover'), 'espèces, '.$week);
			$this->assertEquals($expected, AnalyzeLib::getStructureCategories($this->eStructure, $year, NULL, $week, $search())->sum('turnover'), 'catégories, '.$week);
			$this->assertEquals($expected, AnalyzeLib::getStructureCustomers($this->eStructure, $year, NULL, $week, $search())[$year]->sum('turnover'), 'clients, '.$week);

		}

		$cSaleTurnover = AnalyzeLib::getGlobalTurnover($this->eStructure, [2025, 2026, 2027], NULL, '2026-W53', $search());

		$this->assertEquals([2026], $cSaleTurnover->getColumn('year'), 'seule 2026 a une 53e semaine');
		$this->assertEquals(700.0, $cSaleTurnover[2026]['turnover'], 'et elle compte les ventes du 1er janvier');

		$cSaleTurnover = AnalyzeLib::getGlobalTurnover($this->eStructure, [2025, 2026, 2027], NULL, '2026-W01', $search());

		$this->assertEquals([2027, 2026], $cSaleTurnover->getColumn('year'), 'la première semaine se compare d\'une année à l\'autre');
		$this->assertEquals([800.0, 1600.0], $cSaleTurnover->getColumn('turnover'));

	}

	/** Sans semaine, l'année reste celle du calendrier, du 1er janvier au 31 décembre. */
	public function testYearWithoutWeekIsCivil(): void {

		if($this->deliverAroundNewYears() === FALSE) {
			return;
		}

		$this->assertEquals(310.0, AnalyzeLib::getStructureProducts($this->eStructure, 2026, NULL, NULL, new \Search())->sum('turnover'));

		$cSaleTurnover = AnalyzeLib::getGlobalTurnover($this->eStructure, [2025, 2026, 2027], NULL, NULL, new \Search());

		$this->assertEquals([1200.0, 310.0, 4800.0], $cSaleTurnover->getColumn('turnover'));

	}

	/** Le graphique pose la 53e colonne quand l'une des deux années la porte, et les deux séries gardent la même longueur. */
	public function testChartHasTheLastWeek(): void {

		if($this->deliverAroundNewYears() === FALSE) {
			return;
		}

		$getSeries = function(int $year): array {

			$html = new AnalyzeUi()->getDoublePeriodWeekChart(
				\structure\Member::TURNOVER,
				AnalyzeLib::getStructureWeeks($this->eStructure, $year, new \Search()), $year,
				AnalyzeLib::getStructureWeeks($this->eStructure, $year - 1, new \Search()), $year - 1,
				$this->eStructure
			);

			preg_match_all('/\[[0-9.,]+\]/', html_entity_decode($html), $matches);

			return array_map(fn(string $series) => json_decode($series), $matches[0]);

		};

		[$valuesNow, $valuesBefore, $labels] = $getSeries(2026);

		$this->assertEquals(range(1, 53), $labels, '2026 a 53 semaines');
		$this->assertEquals([1600, 10, 700], [(int)$valuesNow[0], (int)$valuesNow[51], (int)$valuesNow[52]]);
		$this->assertEquals([53, 3200], [count($valuesBefore), (int)$valuesBefore[51]], '2025 garde ses semaines en face');

		[$valuesNow, $valuesBefore, $labels] = $getSeries(2027);

		$this->assertEquals([53, 53, 53], [count($labels), count($valuesNow), count($valuesBefore)], '2027 se compare à une année de 53 semaines');

		[, , $labels] = $getSeries(2025);

		$this->assertEquals(range(1, 52), $labels, 'une année de 52 semaines n\'a pas de colonne vide');

	}

	/** Des ventes de part et d'autre de deux 1er janvier, chacune d'un montant qui la nomme dans une somme. */
	private function deliverAroundNewYears(): bool {

		if($this->assertDecorPresent(AnalyzeLib::getStructureTurnoverBetween($this->eStructure, '2000-01-01', '2099-12-31') === NULL, 'F1 sans aucune vente livrée') === FALSE) {
			return FALSE;
		}

		foreach([
			'2025-12-28' => 3200.0,
			'2025-12-29' => 1600.0,
			'2026-12-27' => 10.0,
			'2026-12-28' => 100.0,
			'2026-12-31' => 200.0,
			'2027-01-01' => 400.0,
			'2027-01-04' => 800.0
		] as $deliveredAt => $price) {
			$this->deliver($deliveredAt, $price);
		}

		return TRUE;

	}

	/**
	 * Une vente livrée d'un article, au prix dit.
	 *
	 * Sans build() : une vente livrée s'obtient dans le produit par la préparation puis la livraison d'une commande,
	 * dont le formulaire vérifie des bornes sans rapport avec ce que l'analyse somme. Le test veut exactement le statut,
	 * la date de livraison et le prix net hors taxes.
	 */
	private function deliver(string $deliveredAt, float $price): void {

		$eSale = new Sale([
			'structure' => $this->eStructure,
			'customer' => $this->eCustomer,
			'profile' => Sale::SALE,
			'type' => Sale::PRIVATE,
			'taxes' => Sale::EXCLUDING,
			'hasVat' => FALSE,
			'items' => 1,
			'preparationStatus' => Sale::DELIVERED,
			'priceExcludingVat' => $price,
			'priceIncludingVat' => $price,
			'deliveredAt' => $deliveredAt,
		]);

		Sale::model()->insert($eSale);

		$eItem = new Item([
			'sale' => $eSale,
			'customer' => $this->eCustomer,
			'structure' => $this->eStructure,
			'product' => $this->eProduct,
			'productVariantOf' => $this->eProduct,
			'type' => Sale::PRIVATE,
			'profile' => Sale::SALE,
			'name' => 'Article de la semaine',
			'unit' => $this->eUnit,
			'number' => 1.0,
			'unitPrice' => $price,
			'price' => $price,
			'netPriceExcludingVat' => $price,
			'netPriceIncludingVat' => $price,
			'organic' => Item::NO,
			'qualities' => new \Set(),
			'status' => Sale::DELIVERED,
			'deliveredAt' => $deliveredAt,
		]);

		Item::model()->insert($eItem);

	}

}

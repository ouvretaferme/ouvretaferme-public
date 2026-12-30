<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'année lue et l'année comparée, dans les listes et dans les fiches de l'analyse des ventes : la fiche d'un produit et
 * celle d'une espèce lisent l'année que leur adresse demande et aucune de celles qui la séparent de l'année lue, leur volume
 * s'additionne par unité et suit le filtre des clients, et ce qui ne se vend plus reste en fin de liste au téléphone. La tête
 * n'y écrit l'année des volumes que face à une autre. La part de chaque client, de chacun de ses mois et de ceux de toute la
 * structure se lit au bureau seulement. Un produit vendu dans plusieurs unités a un onglet par unité, et chaque volume de sa
 * fiche porte celle de l'onglet ouvert. Les particuliers et les professionnels d'une fiche comptent les ventes de ses
 * clients : celles de l'onglet, avec ou sans les produits composés selon ce que la personne affiche. Les mois d'un client et
 * d'une espèce, dans la vue mensuelle des listes, s'additionnent en leur année.
 *
 * Les ventes se posent dans la transaction de la méthode, livrées dans des années où la structure n'en a aucune autre. Les
 * deux fiches et la vue mensuelle sont jouées par leur page, sous l'administrateur du décor.
 *
 * Lancement : dev/test package=selling file=AnalyzeCompare
 */
class AnalyzeCompareTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	/** Révolue, et antérieure à toute vente réelle de la structure. */
	const YEAR = 2012;
	const YEAR_OLD = 2009;

	/** Un prix de vente taxe comprise, à 5,5 %. L'analyse compte hors taxe : 2,11 / 1,055 = 2 €, et 4,22 / 1,055 = 4 €. */
	const PRICE_2 = 2.11;
	const PRICE_4 = 4.22;

	/** 10,55 / 1,055 = 10 € */
	const PRICE_BASKET = 10.55;

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** Une vente livrée le `$day` de `$year`, une ligne par entrée `[produit, quantité, prix unitaire taxe comprise]`. */
	private function sell(int $year, array $lines, Customer $eCustomer = new Customer(), string $day = '06-15', \shop\Shop $eShop = new \shop\Shop()): void {

		$eSale = $this->createSale($eCustomer->empty() ? $this->getCustomerOther() : $eCustomer, [
			'preparationStatus' => Sale::DRAFT,
			'deliveredAt' => $year.'-'.$day,
			'shop' => $eShop,
		]);

		foreach($lines as [$eProduct, $number, $unitPrice]) {
			$cItem = $this->createItem($eSale, $eProduct, $number, $unitPrice);
			$this->assertEquals([5.5], array_values($cItem->getColumn('vatRate')), 'le décor vend à 5,5 %, le taux des montants attendus');
		}

		SaleLib::updatePreparationStatus(SaleLib::getById($eSale['id']), Sale::DELIVERED);

	}

	/** Ce que la page d'une fiche prépare pour l'administrateur du décor. */
	private function openRecord(string $page, array $input): \stdClass {

		// Tous les clients et toutes les ventes, quel que soit le dernier filtre de cet administrateur
		$thrown = $this->replayPage($page, 'analyze', 'GET', $this->getAdmin(), $input + ['structure' => (string)$this->eStructure['id'], 'year' => (string)self::YEAR, 'type' => '', 'transaction' => Sale::SALE]);
		$this->openStructure($this->eStructure);

		return $this->getPrepared($thrown);

	}

	/** Ce que la page des analyses prépare pour un onglet de YEAR en vue mensuelle, sous l'administrateur du décor. */
	private function openMonthly(string $category, array $input = []): \stdClass {

		// `getYears()` garde les années vendues une journée dans Redis, que la transaction n'annule pas
		$key = 'structure-sales-'.$this->eStructure['id'].'-'.\Clock::date();
		\Cache::redis()->delete($key);

		try {
			$thrown = $this->replayPage('ferme/'.$this->eStructure['id'].'/analyses/ventes/'.self::YEAR.'/'.$category, NULL, 'GET', $this->getAdmin(), $input + ['monthly' => 'turnover', 'type' => '', 'transaction' => Sale::SALE]);
		} finally {
			\Cache::redis()->delete($key);
		}

		$this->openStructure($this->eStructure);

		return $this->getPrepared($thrown);

	}

	private function getPrepared(\Throwable $thrown): \stdClass {

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('la page ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/** Le volume et le prix de chaque unité, dans l'ordre et sous la forme du tableau « Volume et prix » d'une fiche. */
	private function getVolumeRows(\Collection $cItemVolume): array {

		// getVolumesTable() est privée : la fiche entière demanderait une vente par unité et par produit
		$html = new \ReflectionMethod(AnalyzeUi::class, 'getVolumesTable')->invoke(new AnalyzeUi(), $cItemVolume, new \Collection(), self::YEAR, self::YEAR - 1);
		$rows = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('tbody > tr') as $row) {
			$rows[] = [$this->getPhoneText($row->querySelector('.util-list-subject')), $this->getPhoneText($row->querySelector('.util-table-stack-action-text'))];
		}

		return $rows;

	}

	public function testVolumesAddUpByUnit(): void {

		$getItem = fn(\product\Unit $eUnit, float $quantity, float $turnover) => new Item(['unit' => $eUnit, 'quantity' => $quantity, 'turnover' => $turnover]);

		$cItemVolume = AnalyzeLib::getVolumes(new \Collection([
			$getItem($this->getUnitPiece(), 5.0, 10.0),
			$getItem($this->getUnitKg(), 5.0, 25.0),
			$getItem(new \product\Unit(), 97.0, 19.4),
			$getItem($this->getUnitKg(), 15.0, 15.0),
		]));

		$this->assertEquals([[20.0, 40.0], [97.0, 19.4], [5.0, 10.0]], array_map(null, $cItemVolume->getColumn('quantity'), $cItemVolume->getColumn('turnover')), 'une ligne par unité, celle qui vend le plus en tête');

		$this->assertEquals([
			// 25 € et 15 € pour 20 kg : 40 / 20, et non la moyenne de 5 € et de 1 €
			['20 kg', '2,00 €'],
			// 19,40 / 97
			['97 u.', '0,20 €'],
			// 10 / 5
			['5 '.$this->getUnitPiece()['short'], '2,00 €'],
		], $this->getVolumeRows($cItemVolume), 'le volume et le prix de chaque unité');

		$cItemVolume = AnalyzeLib::getVolumes(new \Collection([$getItem($this->getUnitKg(), 3.0, 6.0), $getItem($this->getUnitKg(), -3.0, -6.0)]));

		$this->assertEquals([['0 kg', '—']], $this->getVolumeRows($cItemVolume), 'une vente reprise en entier n\'a pas de prix');

	}

	/** Sept mois au dixième de kilo font 0,7 kg de trop peu en flottant : le total s'arrondit comme celui de la base. */
	public function testVolumeOfSeveralMonthsRoundsAsItsTotal(): void {

		$cItem = new \Collection();

		// Du plus vendu au moins vendu : dans cet ordre, la somme flottante finit juste sous le demi
		foreach([3550.4, 3118.1, 2789.6, 1216.8, 998.4, 554.3, 468.9] as $quantity) {
			$cItem[] = new Item(['unit' => $this->getUnitKg(), 'quantity' => $quantity, 'turnover' => $quantity]);
		}

		$this->assertEquals(12697.0, round(AnalyzeLib::getVolumes($cItem)->first()['quantity']), '12 696,5 kg s\'écrivent 12 697 kg');

	}

	/** Le rang d'une espèce nomme ses trois premiers volumes et compte les unités qu'il ne nomme pas. */
	public function testHiddenUnitsAreCounted(): void {

		$getDetail = function(int $number): string {

			$cItemVolume = new \Collection(array_map(fn(int $position) => new Item([
				'quantity' => 10.0 * $position,
				'average' => 2.0,
				'unit' => new \product\Unit(),
			]), range(1, $number)));

			$html = '<p>'.new \ReflectionMethod(AnalyzeUi::class, 'getSalesDetail')->invoke(new AnalyzeUi(), $cItemVolume).'</p>';

			return $this->getPhoneText($this->getPhoneDocument($html)->querySelector('p'));

		};

		$this->assertEquals('10 u. · 20 u. · 30 u.', $getDetail(3), 'rien de caché');
		$this->assertEquals('10 u. · 20 u. · 30 u. · 1 autre unité', $getDetail(4), 'une unité cachée');
		$this->assertEquals('10 u. · 20 u. · 30 u. · 2 autres unités', $getDetail(5), 'deux unités cachées');

	}

	public function testComparedYearIsAnotherYear(): void {

		$years = [2027, 2026, 2022];

		$this->assertEquals(2025, AnalyzeLib::getYearCompare($years, 2026, NULL), 'sans demande, l\'année précédente, même sans vente');
		$this->assertEquals(2022, AnalyzeLib::getYearCompare($years, 2026, 2022), 'une année plus ancienne');
		$this->assertEquals(2027, AnalyzeLib::getYearCompare($years, 2026, 2027), 'une année plus récente');
		$this->assertEquals(2025, AnalyzeLib::getYearCompare($years, 2026, 2026), 'une année ne se compare pas à elle-même');
		$this->assertEquals(2025, AnalyzeLib::getYearCompare($years, 2026, 99999), 'une année que la structure n\'a pas ne se compare pas');

	}

	/** Trois ans séparent les deux années : les ventes des années du milieu n'entrent nulle part. */
	public function testProductRecordReadsTheYearOfItsAddress(): void {

		$eProduct = $this->createProduct('Ai compare '.uniqid(), ['plant' => new \plant\Plant()]);

		$this->sell(self::YEAR_OLD, [[$eProduct, 4.0, self::PRICE_2]]);
		$this->sell(self::YEAR - 1, [[$eProduct, 100.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4]]);

		$data = $this->openRecord('selling/product', ['id' => (string)$eProduct['id'], 'compare' => (string)self::YEAR_OLD]);

		// 10 x 4 € et 4 x 2 €
		$this->checkYears([self::YEAR => 40.0, self::YEAR_OLD => 8.0], $data);
		$this->assertEquals([10.0, 4.0], [$data->cItemVolume->first()['quantity'], $data->cItemVolumeCompare->first()['quantity']], 'les deux volumes sont ceux des deux années');

		foreach([[], ['compare' => '99999']] as $input) {

			$data = $this->openRecord('selling/product', $input + ['id' => (string)$eProduct['id']]);

			// 10 x 4 € et 100 x 2 €
			$this->checkYears([self::YEAR => 40.0, self::YEAR - 1 => 200.0], $data);

		}

	}

	/**
	 * Un produit a changé d'unité entre deux ventes : sa fiche a un onglet par unité, que l'adresse désigne par son seul id.
	 * Chaque volume y porte l'unité de l'onglet, au téléphone comme au bureau.
	 */
	public function testProductRecordWritesTheUnitOfItsTab(): void {

		$eProduct = $this->createProduct('Ai onglets '.uniqid(), ['plant' => new \plant\Plant()]);
		$eUnitStructure = $this->createUnit('Ai'.substr(uniqid(), -8));

		$this->sell(self::YEAR - 1, [[$eProduct, 8.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4]]);

		foreach([[$eUnitStructure, 5.0], [new \product\Unit(), 3.0]] as [$eUnit, $number]) {

			// Une vente prend l'unité que la fiche du produit porte ce jour-là
			$eProduct['unit'] = $eUnit;
			\product\ProductLib::update($eProduct, ['unit']);

			$this->sell(self::YEAR, [[$eProduct, $number, self::PRICE_2]]);

		}

		$tabs = [
			'l\'unité du référentiel' => [(string)$this->getUnitKg()['id'], '10 kg', '10 kg'],
			'l\'unité créée par la structure' => [(string)$eUnitStructure['id'], '5 '.$eUnitStructure['short'], '5 '.$eUnitStructure['short']],
			'les ventes sans unité' => ['', '3 u.', '3'],
			// La plus vendue s'ouvre à sa place
			'une unité que le produit ne vend pas' => [(string)$this->getUnitPiece()['id'], '10 kg', '10 kg'],
		];

		foreach($tabs as $tab => [$unit, $volumePhone, $volumeDesktop]) {

			$warnings = [];
			set_error_handler(function(int $errno, string $message) use(&$warnings): bool {
				$warnings[] = $message;
				return TRUE;
			});

			try {
				$html = $this->getPanelBody($this->openRecord('selling/product', ['id' => (string)$eProduct['id'], 'unit' => $unit]), 'selling/product');
			} finally {
				restore_error_handler();
			}

			$this->assertEquals([], $warnings, $tab.' : la fiche s\'écrit sans avertissement');

			// Le volume et le prix, que le bureau ne liste pas, puis le client, les particuliers, le mois et le total
			$this->checkVolumes($this->getPhoneDocument($html), 5, '/(?<!\d)'.preg_quote($volumePhone, '/').'(?!\w)/u', $tab.', au téléphone');
			$this->checkVolumes($this->getDesktopDocument($html), 4, '/\| '.preg_quote($volumeDesktop, '/').' \|/u', $tab.', au bureau');

		}

	}

	/** Un produit vendu dans deux unités : les particuliers et les professionnels d'un onglet ne comptent pas l'autre. */
	public function testTypesOfAProductAreThoseOfItsTab(): void {

		$eProduct = $this->createProduct('Ai types '.uniqid());

		$this->sell(self::YEAR - 1, [[$eProduct, 8.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4]]);
		$this->sell(self::YEAR, [[$eProduct, 2.0, self::PRICE_4]], $this->getCustomerPro());

		// Une vente prend l'unité que la fiche du produit porte ce jour-là
		$eProduct['unit'] = $this->getUnitPiece();
		\product\ProductLib::update($eProduct, ['unit']);

		$this->sell(self::YEAR - 1, [[$eProduct, 4.0, self::PRICE_2]], $this->getCustomerPro());
		$this->sell(self::YEAR, [[$eProduct, 5.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 3.0, self::PRICE_2]], $this->getCustomerPro());

		$tabs = [
			'le kilo' => [$this->getUnitKg(), [
				self::YEAR => [Customer::PRIVATE => [10.0, 40.0], Customer::PRO => [2.0, 8.0]],
				self::YEAR - 1 => [Customer::PRIVATE => [8.0, 16.0]],
			]],
			'la pièce' => [$this->getUnitPiece(), [
				self::YEAR => [Customer::PRIVATE => [5.0, 10.0], Customer::PRO => [3.0, 6.0]],
				self::YEAR - 1 => [Customer::PRO => [4.0, 8.0]],
			]],
		];

		foreach($tabs as $tab => [$eUnit, $expected]) {
			$this->checkTypes($expected, 'selling/product', $eProduct, $tab, ['unit' => (string)$eUnit['id']]);
		}

		// L'espèce n'a pas d'onglet : ses lignes additionnent les deux unités, comme ses clients
		$this->checkTypes([
			self::YEAR => [Customer::PRIVATE => [15.0, 50.0], Customer::PRO => [5.0, 14.0]],
			self::YEAR - 1 => [Customer::PRIVATE => [8.0, 16.0], Customer::PRO => [4.0, 8.0]],
		], 'selling/plant', $this->getPlant(), 'l\'espèce');

	}

	/** Un produit vendu seul et dans un panier : la fiche compte les paniers ou leurs ingrédients, selon ce que la personne affiche. */
	public function testTypesFollowTheDisplayOfCompositions(): void {

		// Avant le panier, qui allume une fonctionnalité de la structure que les autres tests écrivent après ces lignes
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$eProduct = $this->createProduct('Ai types composés '.uniqid());
		$eProductBasket = $this->createBasket($eProduct);

		$this->sell(self::YEAR - 1, [[$eProduct, 8.0, self::PRICE_2], [$eProductBasket, 1.0, self::PRICE_BASKET]]);
		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4], [$eProductBasket, 3.0, self::PRICE_BASKET]]);
		$this->sell(self::YEAR, [[$eProduct, 4.0, self::PRICE_2]], $this->getCustomerPro());

		$displays = [
			\structure\Member::COMPOSITION => [
				self::YEAR => [Customer::PRIVATE => [10.0, 40.0], Customer::PRO => [4.0, 8.0]],
				self::YEAR - 1 => [Customer::PRIVATE => [8.0, 16.0]],
			],
			// 3 paniers de 2 kg à 10 €, et 1 l'année d'avant
			\structure\Member::INGREDIENT => [
				self::YEAR => [Customer::PRIVATE => [16.0, 70.0], Customer::PRO => [4.0, 8.0]],
				self::YEAR - 1 => [Customer::PRIVATE => [10.0, 26.0]],
			],
		];

		foreach($displays as $display => $expected) {

			$this->setCompositionDisplay($display);

			$this->checkTypes($expected, 'selling/product', $eProduct, 'le produit, affichage « '.$display.' »');
			$this->checkTypes($expected, 'selling/plant', $this->getPlant(), 'son espèce, affichage « '.$display.' »');

			// Le panier garde ses ventes sur sa propre fiche, où l'affichage des ingrédients les ferait toutes sortir
			$this->checkTypes([
				self::YEAR => [Customer::PRIVATE => [3.0, 30.0]],
				self::YEAR - 1 => [Customer::PRIVATE => [1.0, 10.0]],
			], 'selling/product', $eProductBasket, 'le panier, affichage « '.$display.' »');

			// Sans la recherche de la page, qu'une autre lecture de la fiche a déjà réglée sur le panier
			$this->assertEquals([3.0, 30.0], $this->getTypes(AnalyzeLib::getProductTypes($eProductBasket, self::YEAR))[self::YEAR][Customer::PRIVATE] ?? NULL, 'le panier lu seul, affichage « '.$display.' »');

		}

	}

	/** Dans la vue mensuelle, les mois d'un client et d'une espèce comptent un panier ou ses ingrédients, jamais les deux, comme son année. */
	public function testMonthsOfAListAddUpToItsYear(): void {

		// Avant le panier, comme dans testTypesFollowTheDisplayOfCompositions()
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$eProduct = $this->createProduct('Ai mois '.uniqid());
		$eProductBasket = $this->createBasket($eProduct);
		$eShop = $this->getShop();

		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4]], day: '03-15', eShop: $eShop);
		$this->sell(self::YEAR, [[$eProduct, 5.0, self::PRICE_2], [$eProductBasket, 3.0, self::PRICE_BASKET]], eShop: $eShop);
		$this->sell(self::YEAR, [[$eProduct, 4.0, self::PRICE_2]], $this->getCustomerPro());

		// Une commande pas encore livrée, qui ne compte ni dans un mois ni dans l'année
		$this->createItem($this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::CONFIRMED, 'deliveredAt' => self::YEAR.'-06-15', 'shop' => $eShop]), $eProduct, 7.0, self::PRICE_2);

		// Un panier et ses ingrédients valent le même montant : les ventes d'un client ne dépendent pas de l'affichage
		$expectedCustomers = [
			$this->getCustomerOther()['id'] => [3 => 40.0, 6 => 40.0],
			$this->getCustomerPro()['id'] => [6 => 8.0],
		];

		// Un panier n'a pas d'espèce, ses ingrédients en ont une : 3 paniers de 2 kg à 10 €
		$displays = [
			\structure\Member::COMPOSITION => [
				'la structure' => [3 => [10.0, 40.0], 6 => [9.0, 18.0]],
				'la boutique' => [3 => [10.0, 40.0], 6 => [5.0, 10.0]],
			],
			\structure\Member::INGREDIENT => [
				'la structure' => [3 => [10.0, 40.0], 6 => [15.0, 48.0]],
				'la boutique' => [3 => [10.0, 40.0], 6 => [11.0, 40.0]],
			],
		];

		foreach($displays as $display => $expectedPlants) {

			$this->setCompositionDisplay($display);

			$data = $this->openMonthly(\structure\Member::CUSTOMER);

			foreach($expectedCustomers as $customer => $expected) {

				$message = 'le client '.$customer.', affichage « '.$display.' »';
				$months = [];

				foreach($data->ccItemCustomerMonthly[$customer] as $month => $eItem) {
					$months[$month] = $eItem['turnover'];
				}

				ksort($months);

				$this->assertEquals($expected, $months, $message.' : ses mois');
				$this->assertEquals(array_sum($expected), $data->ccItemCustomer[self::YEAR][$customer]['turnover'], $message.' : son année');

			}

			$pages = [
				'la structure' => $this->openMonthly(\structure\Member::ITEM),
				'la boutique' => $this->openMonthly(\structure\Member::SHOP, ['shop' => (string)$eShop['id']]),
			];

			foreach($pages as $what => $data) {

				$message = 'l\'espèce dans '.$what.', affichage « '.$display.' »';
				$expected = $expectedPlants[$what];
				$plant = $this->getPlant()['id'];
				$months = [];

				foreach($data->cccItemPlantMonthly[$plant] as $month => $cItem) {
					$months[$month] = [$cItem->sum('quantity'), $cItem->sum('turnover')];
				}

				ksort($months);

				$cItemYear = $data->cPlant[$plant]['cItem'];

				$this->assertEquals($expected, $months, $message.' : ses mois');
				$this->assertEquals([array_sum(array_column($expected, 0)), array_sum(array_column($expected, 1))], [$cItemYear->sum('quantity'), $cItemYear->sum('turnover')], $message.' : son année');

			}

		}

	}

	/** Une famille vendue dans deux unités et dans un panier, lue sur sa fiche puis sur celle d'une variante. */
	public function testTypesOfAFamily(): void {

		// Avant la famille et le panier, comme dans testTypesFollowTheDisplayOfCompositions()
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$eProductVariant = $this->createProduct('Ai types famille '.uniqid());
		$eProductPrincipal = \product\VariantLib::enable($eProductVariant);

		$this->assertTrue($eProductPrincipal->notEmpty(), 'le décor : la famille');

		$eProductVariantPiece = $this->createProduct('Ai types variante '.uniqid(), ['variantOf' => $eProductPrincipal, 'unit' => $this->getUnitPiece()]);
		$eProductBasket = $this->createBasket($eProductVariant);

		$this->sell(self::YEAR - 1, [[$eProductVariant, 8.0, self::PRICE_2], [$eProductVariantPiece, 1.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProductVariant, 10.0, self::PRICE_4], [$eProductVariantPiece, 5.0, self::PRICE_2], [$eProductBasket, 2.0, self::PRICE_BASKET]]);
		$this->sell(self::YEAR, [[$eProductVariant, 4.0, self::PRICE_2], [$eProductVariantPiece, 3.0, self::PRICE_2]], $this->getCustomerPro());

		$expectedPiece = [
			self::YEAR => [Customer::PRIVATE => [5.0, 10.0], Customer::PRO => [3.0, 6.0]],
			self::YEAR - 1 => [Customer::PRIVATE => [1.0, 2.0]],
		];

		$displays = [
			\structure\Member::COMPOSITION => [10.0, 40.0],
			// 2 paniers de 2 kg à 10 €
			\structure\Member::INGREDIENT => [14.0, 60.0],
		];

		foreach($displays as $display => $private) {

			$this->setCompositionDisplay($display);

			$expected = [
				self::YEAR => [Customer::PRIVATE => $private, Customer::PRO => [4.0, 8.0]],
				self::YEAR - 1 => [Customer::PRIVATE => [8.0, 16.0]],
			];

			$this->checkTypes($expected, 'selling/product', $eProductPrincipal, 'la famille au kilo, affichage « '.$display.' »', ['unit' => (string)$this->getUnitKg()['id']]);
			$this->checkTypes($expectedPiece, 'selling/product', $eProductPrincipal, 'la famille à la pièce, affichage « '.$display.' »', ['unit' => (string)$this->getUnitPiece()['id']]);
			$this->checkTypes($expected, 'selling/product', $eProductVariant, 'la variante au kilo, affichage « '.$display.' »');
			$this->checkTypes($expectedPiece, 'selling/product', $eProductVariantPiece, 'la variante à la pièce, affichage « '.$display.' »');

		}

	}

	/**
	 * Les particuliers et les professionnels d'une fiche, `[année => [type => [volume, ventes]]]`, avec tous ses clients puis avec
	 * chaque type qui achète dans l'année lue : ce sont ses clients rangés par type, et leur somme est celle de ses mois, de ses
	 * semaines et de ses volumes.
	 */
	private function checkTypes(array $expected, string $page, \Element $e, string $what, array $input = []): void {

		foreach(['', ...array_keys($expected[self::YEAR])] as $type) {

			$expectedType = array_filter(array_map(fn(array $values) => ($type === '') ? $values : array_intersect_key($values, [$type => TRUE]), $expected));

			$data = $this->openRecord($page, $input + ['id' => (string)$e['id'], 'type' => $type]);
			$message = $what.', clients « '.$type.' »';

			$this->assertEquals($expectedType, $this->getTypes($data->cItemType), $message.' : par type de client');

			$customers = [];

			foreach($data->ccItemCustomer as $year => $cItem) {

				foreach($cItem as $eItem) {
					$customers[$year][$eItem['customer']['type']][] = [$eItem['quantity'], $eItem['turnover']];
				}

				$customers[$year] = array_map(fn(array $values) => [array_sum(array_column($values, 0)), array_sum(array_column($values, 1))], $customers[$year]);
				ksort($customers[$year]);

			}

			krsort($customers);

			$this->assertEquals($expectedType, $customers, $message.' : ses clients');

			$getTotals = fn(int $position) => [
				array_sum(array_column($expectedType[self::YEAR], $position)),
				array_sum(array_column($expectedType[self::YEAR - 1] ?? [], $position))
			];

			$this->assertEquals($getTotals(0), [$data->cItemVolume->sum('quantity'), $data->cItemVolumeCompare->sum('quantity')], $message.' : ses volumes');
			$this->assertEquals($getTotals(1), [$data->cItemVolume->sum('turnover'), $data->cItemVolumeCompare->sum('turnover')], $message.' : les ventes de ses volumes');
			$this->assertEquals($getTotals(1), [$data->cItemMonth->sum('turnover'), $data->cItemMonthBefore->sum('turnover')], $message.' : ses mois');
			$this->assertEquals($getTotals(1), [$data->cItemWeek->sum('turnover'), $data->cItemWeekBefore->sum('turnover')], $message.' : ses semaines');

		}

	}

	/** Les ventes par type de client d'une fiche, `[année => [type => [volume, ventes]]]`, la dernière année en tête. */
	private function getTypes(\Collection $ccItem): array {

		$types = [];

		foreach($ccItem as $year => $cItem) {

			foreach($cItem as $type => $eItem) {
				$types[$year][$type] = [$eItem['quantity'], $eItem['turnover']];
			}

			ksort($types[$year]);

		}

		krsort($types);

		return $types;

	}

	/** Un panier vendu 10 € hors taxe, composé de deux unités de ce produit depuis plus longtemps que toutes les ventes du test. */
	private function createBasket(\product\Product $eProduct): \product\Product {

		$eProductBasket = $this->createProduct('Ai panier '.uniqid(), [
			'profile' => \product\Product::BASKET,
			'compositionVisibility' => \product\Product::PRIVATE,
			'plant' => new \plant\Plant(),
			'unit' => new \product\Unit(),
			'privatePrice' => self::PRICE_BASKET,
			'pro' => FALSE,
			'proPrice' => NULL,
		]);

		$eSaleComposition = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::COMPOSITION,
			'compositionOf' => $eProductBasket,
			'customer' => new Customer(),
			'type' => Sale::PRIVATE,
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'deliveredAt' => self::YEAR_OLD.'-01-01',
		]);

		SaleLib::create($eSaleComposition);

		$this->createItem(SaleLib::getById($eSaleComposition['id']), $eProduct, 2.0, self::PRICE_4);

		return $eProductBasket;

	}

	/** Les paniers ou leurs ingrédients, comme l'administrateur du décor le choisit sur une fiche. */
	private function setCompositionDisplay(string $display): void {
		$this->assertEquals($display, \structure\MemberLib::setView('viewAnalyzeComposition', $this->eStructure, $display), 'le décor : l\'affichage des produits composés');
	}

	/** Les `$count` rangs vendus d'une fiche écrivent tous un volume de la forme `$pattern`. */
	private function checkVolumes(\Dom\HTMLDocument $document, int $count, string $pattern, string $what): void {

		// Au téléphone, le volume suit le nom du client sans espace, et ce nom finit parfois par un chiffre
		$name = $this->getCustomerOther()->getName();
		$rows = array_map(fn(\Dom\Element $row) => str_replace($name, 'Client', implode(' | ', $this->getCells($row))), iterator_to_array($document->querySelectorAll('tbody > tr')));
		$rowsSold = array_filter($rows, fn(string $row) => str_contains($row, '€'));

		$this->assertEquals($count, count($rowsSold), $what.' : les rangs vendus');
		$this->assertEquals([], array_values(array_filter($rowsSold, fn(string $row) => preg_match($pattern, $row) !== 1)), $what.' : les rangs d\'un autre volume');

	}

	public function testPlantRecordReadsTheYearOfItsAddress(): void {

		$eProduct = $this->createProduct('Ai compare '.uniqid());
		$eProductNew = $this->createProduct('Ai compare neuf '.uniqid());
		$eProductStopped = $this->createProduct('Ai compare arrêté '.uniqid());

		$this->sell(self::YEAR_OLD, [[$eProduct, 16.0, self::PRICE_2], [$eProductStopped, 3.0, self::PRICE_2]]);
		$this->sell(self::YEAR - 1, [[$eProduct, 100.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4], [$eProductNew, 1.0, self::PRICE_2]]);

		$data = $this->openRecord('selling/plant', ['id' => (string)$this->getPlant()['id'], 'compare' => (string)self::YEAR_OLD]);

		// 10 x 4 € + 1 x 2 €, et 16 x 2 € + 3 x 2 €
		$this->checkYears([self::YEAR => 42.0, self::YEAR_OLD => 38.0], $data);

		$html = $this->getPanelBody($data, 'selling/plant');
		$rows = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('tbody > tr') as $row) {

			$url = $row->querySelector('a.util-link-cover')?->getAttribute('href') ?? '';

			// Les rangs des clients s'ouvrent sur leur fiche, ceux des mois n'ouvrent rien
			if(str_starts_with($url, '/produit/')) {
				$rows[] = [$this->getPhoneText($row->querySelector('.util-list-subject')), ...$this->getValues($row), $url];
			}

		}

		$this->assertEquals([
			// (40 - 32) / 32
			[$eProduct['name'], '40 €', '+25 % 32 €', '/produit/'.$eProduct['id']],
			[$eProductNew['name'], '2 €', '—', '/produit/'.$eProductNew['id']],
			[$eProductStopped['name'], '—', '6 €', '/produit/'.$eProductStopped['id']],
		], $rows, 'les produits de la fiche au téléphone, le nouveau sans année d\'avant et l\'arrêté en fin de liste');

		$this->assertFalse(str_contains($this->getDesktopText($html), $eProductStopped['name']), 'le bureau ne liste pas le produit arrêté');
		$this->assertTrue(str_contains($this->getDesktopText($html), $eProductNew['name']), 'témoin : il liste ceux de l\'année');

		foreach([[], ['compare' => '99999']] as $input) {

			$data = $this->openRecord('selling/plant', $input + ['id' => (string)$this->getPlant()['id']]);

			// 10 x 4 € + 1 x 2 €, et 100 x 2 €
			$this->checkYears([self::YEAR => 42.0, self::YEAR - 1 => 200.0], $data);

		}

	}

	/** Le volume d'une espèce, écrit à côté de ses ventes, compte les mêmes clients qu'elles. */
	public function testVolumeFollowsTheCustomers(): void {

		$eProduct = $this->createProduct('Ai clients '.uniqid());

		$this->sell(self::YEAR, [[$eProduct, 10.0, self::PRICE_4]]);
		$this->sell(self::YEAR, [[$eProduct, 7.0, self::PRICE_2]], $this->getCustomerPro());

		$expected = ['' => 17.0, Customer::PRIVATE => 10.0, Customer::PRO => 7.0];

		foreach($expected as $type => $quantity) {

			$data = $this->openRecord('selling/plant', ['id' => (string)$this->getPlant()['id'], 'type' => $type]);

			$this->assertEquals($quantity, $data->e['cItem']->first()['quantity'], 'le volume, clients « '.$type.' »');
			$this->assertEquals($data->cItemMonth->sum('turnover'), $data->cItemVolume->sum('turnover'), 'et ses ventes sont celles des mois, clients « '.$type.' »');

		}

	}

	/** Le bureau ne liste que l'année lue, le téléphone ajoute à la fin ce qui s'est arrêté. */
	public function testStoppedSalesEndTheList(): void {

		$ePlantStopped = $this->createPlant('Ai espèce arrêtée');

		$eProduct = $this->createProduct('Ai liste gardé '.uniqid());
		$eProductNew = $this->createProduct('Ai liste neuf '.uniqid());
		$eProductStopped = $this->createProduct('Ai liste arrêté '.uniqid(), ['plant' => $ePlantStopped]);

		// L'arrêté vendait plus que les autres : rangé par ses ventes, il viendrait en tête
		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2], [$eProductStopped, 50.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 12.0, self::PRICE_2], [$eProductNew, 3.0, self::PRICE_2]]);

		$search = fn() => new \Search()->sort('turnover-');
		$getProducts = fn(int $year) => AnalyzeLib::getStructureProducts($this->eStructure, $year, NULL, NULL, new \Search());
		$getPlants = fn(int $year) => AnalyzeLib::getStructurePlants($this->eStructure, $year, NULL, NULL, new \Search());

		$html = new AnalyzeUi()->getBestProductsTable($getProducts(self::YEAR), self::YEAR, cItemProductCompare: $getProducts(self::YEAR - 1), yearCompare: self::YEAR - 1, search: $search());

		$this->assertEquals([
			// 12 x 2 € face à 10 x 2 €
			[$eProduct['name'], '24 €', '+20 % 20 €', [$eProduct['id'], self::YEAR, self::YEAR - 1]],
			[$eProductNew['name'], '6 €', '—', [$eProductNew['id'], self::YEAR, self::YEAR - 1]],
			// Sa fiche s'ouvre sur l'année où il se vendait
			[$eProductStopped['name'], '—', '100 €', [$eProductStopped['id'], self::YEAR - 1, NULL]],
		], $this->getRows($html), 'les produits au téléphone');

		$this->assertFalse(str_contains($this->getDesktopText($html), $eProductStopped['name']), 'le bureau ne liste pas le produit arrêté');
		$this->assertTrue(str_contains($this->getDesktopText($html), $eProductNew['name']), 'témoin : il liste ceux de l\'année');

		// getBestPlantsTable() est protégée : la sous-classe l'ouvre au test sans changer ce qu'elle rend
		$html = new class extends AnalyzeUi {

			public function table(\Collection $cPlant, int $year, \Collection $cPlantCompare, \Search $search): string {
				return $this->getBestPlantsTable($cPlant, $year, cPlantCompare: $cPlantCompare, yearCompare: $year - 1, search: $search);
			}

		}->table($getPlants(self::YEAR), self::YEAR, $getPlants(self::YEAR - 1), $search());

		$this->assertEquals([
			// 24 € + 6 € face à 20 €
			[$this->getPlant()['name'], '30 €', '+50 % 20 €', [$this->getPlant()['id'], self::YEAR, self::YEAR - 1]],
			[$ePlantStopped['name'], '—', '100 €', [$ePlantStopped['id'], self::YEAR - 1, NULL]],
		], $this->getRows($html), 'les espèces au téléphone');

		$this->assertFalse(str_contains($this->getDesktopText($html), $ePlantStopped['name']), 'le bureau ne liste pas l\'espèce arrêtée');

	}

	/** Une liste qui met deux années côte à côte dit de laquelle sont ses volumes, et une année seule n'a rien à préciser. */
	public function testTheHeadOfAListDatesItsVolumes(): void {

		$eCategory = new \product\Category(['structure' => $this->eStructure, 'name' => 'Ai catégorie '.uniqid(), 'icon' => NULL]);
		\product\CategoryLib::create($eCategory);

		$eProduct = $this->createProduct('Ai tête '.uniqid(), ['category' => $eCategory]);

		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 12.0, self::PRICE_2]]);

		$getSales = fn(int $year) => [
			AnalyzeLib::getStructureProducts($this->eStructure, $year, NULL, NULL, new \Search()),
			AnalyzeLib::getStructurePlants($this->eStructure, $year, NULL, NULL, new \Search()),
			AnalyzeLib::getStructureCategories($this->eStructure, $year, NULL, NULL, new \Search()),
		];

		$getHeads = function(?int $yearCompare) use($getSales): array {

			[$cItemProduct, $cPlant, $cItemCategory] = $getSales(self::YEAR);
			[$cItemProductCompare, $cPlantCompare, $cItemCategoryCompare] = ($yearCompare === NULL) ? [new \Collection(), new \Collection(), new \Collection()] : $getSales($yearCompare);

			return $this->getPhoneCompareHeads($this->getPhoneDocument(new AnalyzeUi()->getBestSeller($this->eStructure, $cItemProduct, new \Collection(), $cPlant, new \Collection(), $cItemCategory, self::YEAR, $cItemProductCompare, $cPlantCompare, $cItemCategoryCompare, $yearCompare, [self::YEAR => 1, self::YEAR - 1 => 1], NULL, NULL, NULL, new \Search()->sort('turnover-'))));

		};

		$this->assertEquals([
			['Produit', 'Volume et prix 2012', 'Ventes 2012', '2011'],
			['Espèce', 'Volume 2012', 'Ventes 2012', '2011'],
			['Catégorie', 'Volume 2012', 'Ventes 2012', '2011'],
		], $getHeads(self::YEAR - 1), 'face à une autre année');

		$this->assertEquals([
			['Produit', 'Volume et prix', 'Ventes', ''],
			['Espèce', 'Volume', 'Ventes', ''],
			['Catégorie', 'Volume', 'Ventes', ''],
		], $getHeads(NULL), 'une année seule');

		$html = new AnalyzeUi()->getBestProductsTable($getSales(self::YEAR)[0], self::YEAR, search: new \Search()->sort('turnover-'), hide: ['average']);

		$this->assertEquals([['Produit', 'Volume', 'Ventes', '']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'une liste sans prix ne l\'annonce pas');

	}

	/** Chaque liste d'une fiche suit la même règle, et le volume de l'année d'avant reste sous celui de l'année. */
	public function testTheHeadOfARecordDatesItsVolumes(): void {

		$eProduct = $this->createProduct('Ai fiche '.uniqid());
		$eProductOther = $this->createProduct('Ai fiche voisine '.uniqid());

		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2], [$eProductOther, 1.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 12.0, self::PRICE_2], [$eProductOther, 1.0, self::PRICE_2]]);

		$getDocument = fn(string $page, \Element $e, int $year) => $this->getPhoneDocument($this->getPanelBody($this->openRecord($page, ['id' => (string)$e['id'], 'year' => (string)$year]), $page));

		$document = $getDocument('selling/product', $eProduct, self::YEAR);

		$this->assertEquals([
			['Volume et prix', '', '2012', '2011'],
			['Ventes par client', 'Volume et prix 2012', '2012', '2011'],
			['Mois', 'Volume et prix 2012', '2012', '2011'],
		], $this->getPhoneCompareHeads($document), 'un produit, face à une autre année');

		// (12 - 10) / 10
		$this->assertEquals('+20 % 10 kg', $this->getPhoneText($document->querySelector('tbody .util-annotation')), 'son volume de l\'année d\'avant');

		$this->assertEquals([
			['Volume et prix', '', '2011', ''],
			['Ventes par client', 'Volume et prix', '2011', ''],
			['Mois', 'Volume et prix', '2011', ''],
		], $this->getPhoneCompareHeads($getDocument('selling/product', $eProduct, self::YEAR - 1)), 'un produit dans sa première année');

		$this->assertEquals([
			['Volume et prix', '', '2012', '2011'],
			['Ventes par client', '', '2012', '2011'],
			['Ventes par produit', 'Volume et prix 2012', '2012', '2011'],
			['Mois', 'Volume 2012', '2012', '2011'],
		], $this->getPhoneCompareHeads($getDocument('selling/plant', $this->getPlant(), self::YEAR)), 'une espèce, face à une autre année');

		$this->assertEquals([
			['Volume et prix', '', '2011', ''],
			['Ventes par client', '', '2011', ''],
			['Ventes par produit', 'Volume et prix', '2011', ''],
			['Mois', 'Volume', '2011', ''],
		], $this->getPhoneCompareHeads($getDocument('selling/plant', $this->getPlant(), self::YEAR - 1)), 'une espèce dans sa première année');

	}

	/** Un client se lit face à l'année d'avant, et sa part des ventes ne s'écrit qu'au bureau, comme dans le graphique. */
	public function testCustomersKeepTheirShareForTheDesktop(): void {

		$eProduct = $this->createProduct('Ai clients comparés '.uniqid(), ['plant' => new \plant\Plant()]);
		$eCustomer = $this->getCustomerOther();
		$eCustomerNew = $this->getCustomerPro();

		// 10 x 2 € l'année d'avant, puis 6 x 4 € et 4 x 2 €
		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2]], $eCustomer);
		$this->sell(self::YEAR, [[$eProduct, 6.0, self::PRICE_4]], $eCustomer);
		$this->sell(self::YEAR, [[$eProduct, 4.0, self::PRICE_2]], $eCustomerNew);

		$getHtml = fn(int $year, ?int $month) => new AnalyzeUi()->getBestCustomers($this->eStructure, AnalyzeLib::getStructureCustomers($this->eStructure, $year, $month, NULL, new \Search()), new \Collection(), $year, $month, NULL, NULL, new \Search()->sort('turnover-'));

		$getRows = fn(string $html) => array_map(fn(\Dom\Element $row) => [$this->getCells($row), $row->querySelector('a.util-link-cover')?->getAttribute('href')], iterator_to_array($this->getPhoneDocument($html)->querySelectorAll('tbody > tr')));

		$html = $getHtml(self::YEAR, NULL);
		$getUrl = fn(Customer $eCustomer) => '/selling/customer:analyze?id='.$eCustomer['id'].'&year='.self::YEAR;

		$this->assertEquals([
			// (24 - 20) / 20
			[[$eCustomer->getName(), '24 €', '+20 % 20 €'], $getUrl($eCustomer)],
			[[$eCustomerNew->getName(), '8 €', '—'], $getUrl($eCustomerNew)],
		], $getRows($html), 'l\'année au téléphone, sans la part');

		$this->assertEquals([['Client', '', 'Ventes 2012', '2011']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'la tête nomme les deux années');

		$this->assertEquals([
			// 24 et 8 sur 32
			[$eCustomer->getName(), '24 €', '75 %', '20 €', '100 %'],
			[$eCustomerNew->getName(), '8 €', '25 %', '—'],
		], array_map($this->getCells(...), iterator_to_array($this->getDesktopDocument($html)->querySelectorAll('tbody > tr'))), 'le bureau garde les parts');

		$this->assertEquals([
			[[$eCustomer->getName(), '24 €', '+20 % 20 €'], NULL],
			[[$eCustomerNew->getName(), '8 €', '—'], NULL],
		], $getRows($getHtml(self::YEAR, 6)), 'un mois, qui n\'ouvre pas l\'analyse de l\'année');

		$html = $getHtml(self::YEAR - 1, NULL);

		$this->assertEquals([[[$eCustomer->getName(), '20 €'], '/selling/customer:analyze?id='.$eCustomer['id'].'&year='.(self::YEAR - 1)]], $getRows($html), 'sans vente l\'année d\'avant, rien à comparer');
		$this->assertEquals([['Client', '', 'Ventes', '']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'et la tête ne nomme aucune année');

	}

	/** Un mois de la fiche d'un client se lit face au même mois de l'année d'avant, sa part au bureau seulement. */
	public function testMonthsOfACustomerKeepTheirShareForTheDesktop(): void {

		$eProduct = $this->createProduct('Ai mois du client '.uniqid(), ['plant' => new \plant\Plant()]);

		// 10 x 2 € l'année d'avant, puis 6 x 4 €
		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 6.0, self::PRICE_4]]);

		$html = $this->getPanelBody($this->openRecord('selling/customer', ['id' => (string)$this->getCustomerOther()['id']]), 'selling/customer');

		$getMonths = function(\Dom\HTMLDocument $document): array {

			$months = [];

			foreach($document->querySelectorAll('tbody > tr') as $row) {

				$cells = $this->getCells($row);

				if(($cells[0] ?? '') === 'Juin') {
					$months[] = $cells;
				}

			}

			return $months;

		};

		$this->assertEquals([['Juin', '24 €', '+20 % 20 €']], $getMonths($this->getPhoneDocument($html)), 'au téléphone');
		$this->assertEquals([['Juin', '24 €', '100 %']], $getMonths($this->getDesktopDocument($html)), 'au bureau');

	}

	/** La saisonnalité lit chaque mois face au même mois de l'année d'avant, ses parts au bureau seulement. */
	public function testMonthsOfTheStructureKeepTheirShareForTheDesktop(): void {

		$eProduct = $this->createProduct('Ai saisonnalité '.uniqid(), ['plant' => new \plant\Plant()]);

		// L'année d'avant, 10 x 2 € en mars et autant en juin. Puis juin seul : 6 x 4 € à un particulier, 4 x 2 € à un professionnel
		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2]], day: '03-15');
		$this->sell(self::YEAR - 1, [[$eProduct, 10.0, self::PRICE_2]]);
		$this->sell(self::YEAR, [[$eProduct, 6.0, self::PRICE_4]]);
		$this->sell(self::YEAR, [[$eProduct, 4.0, self::PRICE_2]], $this->getCustomerPro());

		$getMonths = fn(int $year) => AnalyzeLib::getStructureMonths($this->eStructure, $year, new \Search());
		$getWeeks = fn(int $year) => AnalyzeLib::getStructureWeeks($this->eStructure, $year, new \Search());
		$getHtml = fn(int $year) => new AnalyzeUi()->getPeriod($this->eStructure, $year, $getMonths($year), $getMonths($year - 1), $getWeeks($year), $getWeeks($year - 1), new \Search());
		$getRows = fn(\Dom\HTMLDocument $document) => array_map($this->getCells(...), iterator_to_array($document->querySelectorAll('tbody > tr')));

		$html = $getHtml(self::YEAR);

		$this->assertEquals([
			['Mars', '—', '20 €'],
			// (32 - 20) / 20, puis (32 - 40) / 40
			['Juin', '32 €', '+60 % 20 €'],
			['Total', '32 €', '-20 % 40 €'],
		], $getRows($this->getPhoneDocument($html)), 'au téléphone, un mois sans vente dans aucune des deux années n\'a pas de rang');

		$this->assertEquals([['Mois', '', '2012', '2011']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'la tête nomme les deux années');

		$rows = $getRows($this->getDesktopDocument($html));

		$this->assertEquals(13, count($rows), 'le bureau garde les douze mois et leur total');
		$this->assertEquals(['Juin', '32 €', '100 %', '24 €', '75 %25 %', '8 €'], $rows[5], 'avec leurs parts');

		$html = $getHtml(self::YEAR - 1);

		$this->assertEquals([
			['Mars', '20 €'],
			['Juin', '20 €'],
			['Total', '40 €'],
		], $getRows($this->getPhoneDocument($html)), 'sans vente l\'année d\'avant, rien à comparer');
		$this->assertEquals([['Mois', '', '2011', '']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'et la tête ne nomme pas cette année');

	}

	/** Le texte de chaque cellule d'un rang, les vides écartées. */
	private function getCells(\Dom\Element $row): array {
		return array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->children)), fn(string $text) => $text !== ''));
	}

	private function createPlant(string $name): \plant\Plant {

		$ePlant = new \plant\Plant([
			'structure' => $this->eStructure,
			'name' => $name.' '.uniqid(),
			'reference' => new \plant\Plant(),
			'cycle' => \plant\Plant::ANNUAL,
			'family' => new \reference\PlantFamily(),
			'color' => '#373737',
		]);

		\plant\PlantLib::create($ePlant);

		return \plant\PlantLib::getById($ePlant['id']);

	}

	/** Les ventes de chaque année, dans les clients et leurs types comme dans les mois et les semaines : aucune autre année n'y entre. */
	private function checkYears(array $expected, \stdClass $data): void {

		[$year, $yearCompare] = array_keys($expected);

		$this->assertEquals([$year, $yearCompare], [$data->year, $data->yearCompare], 'les deux années');

		foreach(['par client' => $data->ccItemCustomer, 'par type de client' => $data->cItemType] as $what => $ccItem) {

			$turnovers = [];

			foreach($ccItem as $yearSold => $cItem) {
				$turnovers[$yearSold] = $cItem->sum('turnover');
			}

			krsort($turnovers);

			$this->assertEquals($expected, $turnovers, $what);

		}

		$this->assertEquals(array_values($expected), [$data->cItemMonth->sum('turnover'), $data->cItemMonthBefore->sum('turnover')], 'par mois');
		$this->assertEquals(array_values($expected), [$data->cItemWeek->sum('turnover'), $data->cItemWeekBefore->sum('turnover')], 'par semaine');

	}

	/**
	 * Les rangs d'une liste au téléphone : le nom, la valeur, celle d'avant, et la fiche ouverte avec ses années. Elle se lit
	 * sur le lien qui couvre le rang, le seul que le doigt atteint : celui du nom mène à la page du produit ou de l'espèce.
	 */
	private function getRows(string $html): array {

		$rows = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('tbody > tr') as $row) {

			parse_str(parse_url($row->querySelector('a.util-link-cover')?->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);

			$rows[] = [
				$this->getPhoneText($row->querySelector('.util-list-subject')),
				...$this->getValues($row),
				[(int)($query['id'] ?? 0), (int)($query['year'] ?? 0), isset($query['compare']) ? (int)$query['compare'] : NULL],
			];

		}

		return $rows;

	}

	/** Le panneau d'une fiche. Sa vue le rend sans rien imprimer, et renderReplayed() ne garde que ce qui s'imprime. */
	private function getPanelBody(\stdClass $data, string $page): string {

		$view = $this->getView($page, 'analyze');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

		return new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template)->body;

	}

	private function getValues(\Dom\Element $row): array {

		return [
			$this->getPhoneText($row->querySelector('.util-table-stack-action-text')),
			$this->getPhoneText($row->querySelector('.util-table-compare-before')),
		];

	}

	private function getDesktopText(string $html): string {
		return $this->getPhoneText($this->getDesktopDocument($html)->querySelector('body'));
	}

}
?>

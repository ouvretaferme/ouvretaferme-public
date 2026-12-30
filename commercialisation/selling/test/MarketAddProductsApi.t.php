<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * PATCH market/{id}/addProducts (commercialisation/selling/api/Market_0_1beta.a.php) : un article oublié à la préparation
 * d'un marché s'ajoute depuis la caisse, sous les règles de l'écran du marché. L'article ajouté se vend, ce qui était vendu
 * ne bouge pas, une vente scellée avant l'ajout entre encore, un envoi rejoué ne crée pas de second article, et un envoi
 * refusé n'ajoute rien.
 *
 * Deux envois au même moment se jouent à deux processus dans MarketAddProductsLock.
 *
 * Lancement : dev/test package=selling file=MarketAddProductsApi
 */
class MarketAddProductsApiTest extends MarketMobileFixtureTest {

	use \structure\PageReplayFixture;

	const KEY = '5d1c8e3a-7f42-4b96-a0d8-3e6b9c2f7a15';

	private function add(int|Sale $market, array $productsList): array {
		return $this->callApi('PATCH', 'market/{id}/addProducts', body: ['productsList' => $productsList], get: ['id' => ($market instanceof Sale) ? $market['id'] : $market]);
	}

	/** L'appel d'un poste, joué par MarketAddProductsLock dans un second processus : le numéro de sa connexion, puis la réponse. */
	public function addFromProgram(int $market, array $productsList): void {

		$this->init();
		$this->setAdminOnline();

		fwrite(STDOUT, Sale::model()->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn()."\n");
		fwrite(STDOUT, json_encode($this->add($market, $productsList))."\n");

	}

	/** L'ajout de l'écran, rejoué de même par sa page : le numéro de la connexion, puis les refus. */
	public function addByPageFromProgram(int $market, array $line): void {

		$this->init();
		$this->setAdminOnline();

		fwrite(STDOUT, Sale::model()->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn()."\n");

		$thrown = $this->replayPost('selling/item:doCreateCollection', $this->getPageInput($market, $line));

		fwrite(STDOUT, json_encode(($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown))."\n");

	}

	/** Le corps que le formulaire de l'écran poste pour un article. */
	private function getPageInput(int $market, array $line): array {

		$input = ['sale' => $market];

		foreach(['unitPriceDiscount' => '', 'packaging' => '', 'unit' => '', 'price' => '', 'number' => '', 'qualities' => []] + $line as $property => $value) {
			$input[$property] = [$value];
		}

		return $input;

	}

	/** La ligne que la caisse envoie pour un produit : son taux, et le prix du jour. */
	private function getLine(\product\Product $eProduct = new \product\Product(), array $more = []): array {

		return $more + [
			'product' => $eProduct->empty() ? NULL : $eProduct['id'],
			'nature' => Item::GOOD,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => $eProduct->empty() ? 'Confiture du décor' : $eProduct['name'],
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => 4.5,
			'unitPriceInitial' => NULL,
			'number' => NULL,
			'price' => NULL,
			'vatRate' => 5.5,
		];

	}

	/** Les articles du marché en base, par id. */
	private function readItems(int|Sale $market): array {

		$items = [];

		foreach(Item::model()
			->select(['id', 'product', 'name', 'unitPrice', 'number', 'price', 'netPriceIncludingVat', 'netPriceExcludingVat', 'status'])
			->whereSale($market)
			->whereIngredientOf(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eItem) {

			$items[$eItem['id']] = ['product' => $eItem['product']->empty() ? NULL : $eItem['product']['id']] + $eItem->extracts(['name', 'unitPrice', 'number', 'price', 'netPriceIncludingVat', 'netPriceExcludingVat', 'status']);

		}

		return $items;

	}

	private function readTotals(Sale $eSaleMarket): array {

		return Sale::model()
			->select(['priceIncludingVat', 'priceExcludingVat', 'vat', 'vatByRate', 'marketSales', 'preparationStatus', 'paymentStatus'])
			->whereId($eSaleMarket['id'])
			->get()
			->getArrayCopy();

	}

	private function getInput(int $sequence, array $more = []): array {

		return $more + [
			'key' => self::KEY,
			'pending' => 0,
			'marketSequence' => $sequence,
			'marketChainHash' => NULL,
			'soldAt' => \Clock::date().' 09:30:00',
		];

	}

	/** Un marché ouvert à la vente, où un poste a encaissé trois ventes d'un article à 3 €. */
	private function createMarketSold(): Sale {

		$eSaleMarket = $this->createMarketWithDevice(self::KEY);

		foreach([1, 2, 3] as $sequence) {
			$this->sendFromDevice($eSaleMarket, $this->getInput($sequence));
		}

		$this->assertEquals([3, 9.0], [$this->readTotals($eSaleMarket)['marketSales'], $this->readTotals($eSaleMarket)['priceIncludingVat']], 'trois ventes de 3 €');

		return $eSaleMarket;

	}

	/** Un refus de l'envoi entier : son code en tête de réponse, et les articles du marché comme avant. */
	private function assertNothingAdded(int $status, array $codes, Sale $eSaleMarket, array $productsList, string $message): array {

		$before = $this->readItems($eSaleMarket);

		$response = $this->add($eSaleMarket, $productsList);

		$this->assertEquals([$status, $codes], [$response['status'], array_column($response['body'], 'code')], $message.' : '.json_encode($response['body']));
		$this->assertEquals($before, $this->readItems($eSaleMarket), $message.' : rien n\'est ajouté');

		return $response;

	}

	public function testAnAddedItemIsSoldAndTheOthersDoNotMove(): void {

		$eSaleMarket = $this->createMarketSold();
		$eProduct = $this->createProduct('Radis oublié');

		$itemsBefore = $this->readItems($eSaleMarket);
		$totalsBefore = $this->readTotals($eSaleMarket);

		$response = $this->add($eSaleMarket, [$this->getLine($eProduct), $this->getLine(more: ['unitPrice' => 6.0])]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([$eSaleMarket['id'], 3, Sale::SELLING], [$response['body']['id'], $response['body']['itemsCount'], $response['body']['preparationStatus']], 'la réponse est le marché, toujours ouvert');

		[$itemSold, $itemProduct, $itemName] = $response['body']['items'];

		$this->assertEquals([$eProduct['id'], 'Radis oublié', 4.5, 0.0, 0.0], [$itemProduct['product'], $itemProduct['name'], $itemProduct['unitPrice'], $itemProduct['number'], $itemProduct['price']], 'l\'article du produit, au prix envoyé, sans rien de vendu');
		$this->assertEquals([NULL, 'Confiture du décor', 6.0, 0.0], [$itemName['product'], $itemName['name'], $itemName['unitPrice'], $itemName['number']], 'l\'article sans produit');

		$this->assertEquals($itemsBefore, array_slice($this->readItems($eSaleMarket), 0, 1, TRUE), 'l\'article déjà vendu garde ses cumuls');
		$this->assertEquals([3.0, 9.0], [$itemSold['number'], $itemSold['price']], 'trois vendus pour 9 €');
		$this->assertEquals($totalsBefore, $this->readTotals($eSaleMarket), 'les totaux du marché ne bougent pas');
		$this->assertEquals(3.0, \product\ProductLib::getById($eProduct['id'])['privatePrice'], 'le prix du produit non plus');

		// Une vente du poste cite l'article ajouté par son id
		$sale = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $this->getInput(4, ['items' => [[
			'parent' => $itemProduct['id'],
			'locked' => Item::PRICE,
			'number' => 20000,
			'unitPrice' => 45000,
			'unitPriceInitial' => NULL,
			'price' => 900,
			'packaging' => NULL,
		]]])));

		$this->assertEquals([201, 9.0], [$sale['status'], $sale['body']['priceIncludingVat'] ?? NULL], json_encode($sale['body']));

		$items = $this->readItems($eSaleMarket);

		$this->assertEquals([2.0, 9.0], [$items[$itemProduct['id']]['number'], $items[$itemProduct['id']]['price']], 'l\'article ajouté compte ce qui s\'y vend');
		$this->assertEquals([4, 18.0], [$this->readTotals($eSaleMarket)['marketSales'], $this->readTotals($eSaleMarket)['priceIncludingVat']], 'et le marché aussi');

		$this->assertEquals(200, $this->closeFromApi($eSaleMarket)['status'], 'le marché se clôt');

	}

	/**
	 * Les totaux du marché sont la somme de ses ventes, chacune arrondie : trois ventes de 1,10 € à 5,5 % font 3,12 € hors
	 * taxe, là où 3,30 € d'articles en feraient 3,13. L'ajout garde les premiers.
	 */
	public function testTheTotalsStayTheSumOfTheSales(): void {

		$eSaleMarket = $this->createMarketWithDevice(self::KEY);
		$parent = array_key_first($this->readItems($eSaleMarket));

		foreach([1, 2, 3] as $sequence) {
			$this->sendFromDevice($eSaleMarket, $this->getInput($sequence, ['items' => [[
				'parent' => $parent,
				'locked' => Item::PRICE,
				'number' => 10000,
				'unitPrice' => 11000,
				'unitPriceInitial' => NULL,
				'price' => 110,
				'packaging' => NULL,
			]]]));
		}

		$totals = $this->readTotals($eSaleMarket);
		$this->assertEquals([3.30, 3.12, 0.18], [$totals['priceIncludingVat'], $totals['priceExcludingVat'], $totals['vat']], 'la somme des trois ventes');

		$this->assertEquals(200, $this->add($eSaleMarket, [$this->getLine()])['status']);
		$this->assertEquals($totals, $this->readTotals($eSaleMarket), 'les totaux ne bougent pas');

	}

	/** Le poste a scellé sa vente avant l'ajout et ne l'envoie qu'après : elle entre, et son service reste ouvert. */
	public function testASaleSealedBeforeTheAdditionStillEnters(): void {

		$eSaleMarket = $this->createMarketSold();

		$body = ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $this->getInput(4));

		$this->assertEquals(200, $this->add($eSaleMarket, [$this->getLine($this->createProduct('Radis oublié'))])['status']);

		$sale = $this->callApi('POST', 'marketSale', body: $body);

		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));
		$this->assertEquals([4, 12.0], [$this->readTotals($eSaleMarket)['marketSales'], $this->readTotals($eSaleMarket)['priceIncludingVat']], 'la vente compte dans le marché');
		$this->assertEquals(0, MarketDeviceSetAside::model()->whereMarket($eSaleMarket)->count(), 'aucune vente n\'est mise de côté');
		$this->assertEquals(MarketDevice::OPEN, MarketDevice::model()->whereMarket($eSaleMarket)->getValue('status'), 'le service du poste reste ouvert');

	}

	public function testAMarketInPreparationKeepsThePlannedQuantity(): void {

		foreach([Sale::DRAFT, Sale::CONFIRMED] as $status) {

			$eSaleMarket = $this->createMarket(['preparationStatus' => $status]);

			$response = $this->add($eSaleMarket, [$this->getLine($this->createProduct('Radis '.$status), ['number' => 12])]);

			$this->assertEquals([200, 2, 12.0], [$response['status'], count($response['body']['items'] ?? []), $response['body']['items'][1]['number'] ?? NULL], $status.' : '.json_encode($response['body']));

		}

	}

	/** Le corps le plus court que la référence annonce. En préparation, un article n'a ni quantité ni montant tant qu'on n'en donne pas. */
	public function testTheProductGivesWhatTheCallLeavesOut(): void {

		$line = fn(\product\Product $eProduct, array $more = []): array => $more + ['product' => $eProduct['id'], 'locked' => Item::PRICE, 'unitPrice' => 4.5, 'vatRate' => 5.5];

		foreach([Sale::DRAFT => NULL, Sale::SELLING => 0.0] as $status => $sold) {

			$eSaleMarket = $this->createMarket(['preparationStatus' => $status]);
			$eProduct = $this->createProduct('Radis bio '.$status, ['organic' => \product\Product::YES]);

			$response = $this->add($eSaleMarket, [$line($eProduct)]);
			$item = $response['body']['items'][1] ?? [];

			$this->assertEquals([200, 'Radis bio '.$status, Item::YES, Item::GOOD, $sold, $sold], [$response['status'], $item['name'] ?? NULL, $item['organic'] ?? NULL, $item['nature'] ?? NULL, $item['number'] ?? NULL, $item['price'] ?? NULL], $status.' : '.json_encode($response['body']));

			$this->assertNothingAdded(400, ['Item::organic.check', 'Sale::productsList.refused'], $eSaleMarket, [$line($this->createProduct('Navet '.$status), ['organic' => 'peut-être'])], 'une valeur inconnue');
			$this->assertNothingAdded(400, ['Item::organic.check', 'Sale::productsList.refused'], $eSaleMarket, [$this->getLine(more: ['organic' => NULL])], 'sans produit, rien ne la donne');

		}

	}

	/** Le marché s'ouvre entre le contrôle de l'envoi et son écriture : la quantité prévue se perdrait derrière un succès. */
	public function testAMarketOpenedDuringTheCallIsRefused(): void {

		$eSaleMarket = SaleLib::getById($this->createMarket(['preparationStatus' => Sale::CONFIRMED])['id']);
		$before = $this->readItems($eSaleMarket);

		$cItem = ItemLib::buildFromInput($eSaleMarket, ['productsList' => [$this->getLine(more: ['number' => 12])]], TRUE, 'api');

		// Sans le Lib : l'autre personne ouvre le marché, et seul compte ici l'état relu sous le verrou
		Sale::model()->update(new Sale(['id' => $eSaleMarket['id']]), ['preparationStatus' => Sale::SELLING]);

		$fw = new \FailWatch();
		ItemLib::createCollectionUnderLock($eSaleMarket, $cItem, 'saleLockedApi', keepExisting: TRUE);

		$this->assertEquals(['Item::saleLockedApi'], array_column($fw->get(), 1));
		$this->assertEquals($before, $this->readItems($eSaleMarket), 'rien n\'est ajouté');

	}

	/** Un marché ouvert ne reçoit ni quantité ni montant : l'article partirait à zéro derrière un succès. */
	public function testAnOpenMarketRefusesAQuantityAndAnAmount(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eProduct = $this->createProduct('Radis oublié');

		$response = $this->assertNothingAdded(400, ['Item::number.unavailable', 'Sale::productsList.refused'], $eSaleMarket, [$this->getLine($eProduct, ['number' => 12])], 'une quantité');

		$this->assertEquals("Sur un marché ouvert, la quantité d'un article est celle de vos ventes. Envoyez null.", $response['body'][0]['message']);

		$response = $this->assertNothingAdded(400, ['Item::price.unavailable', 'Sale::productsList.refused'], $eSaleMarket, [$this->getLine($eProduct, ['price' => 9.0])], 'un montant');

		$this->assertEquals("Le montant d'un article de marché est celui de vos ventes. Envoyez null.", $response['body'][0]['message']);

		$this->assertEquals(200, $this->add($eSaleMarket, [$this->getLine($eProduct, ['number' => 0, 'price' => 0])])['status'], 'zéro est ce qui s\'écrit');

	}

	public function testAClosedMarketIsRefused(): void {

		$eSaleMarket = $this->createMarketSold();

		$this->assertEquals(200, $this->closeFromApi($eSaleMarket)['status'], 'le marché se clôt');

		$totals = $this->readTotals($eSaleMarket);

		$response = $this->assertNothingAdded(412, ['accept_create_items'], $eSaleMarket, [$this->getLine($this->createProduct('Radis oublié'))], 'un marché clos');

		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH market/{id}/addProducts']['precondition']['accept_create_items'], $response['body'][0]['message'] ?? NULL);
		$this->assertEquals($totals, $this->readTotals($eSaleMarket), 'ses totaux restent ceux de la clôture');

		$this->assertNothingAdded(412, ['accept_create_items'], $this->createMarket(['preparationStatus' => Sale::CANCELED]), [$this->getLine($this->createProduct('Radis annulé'))], 'un marché annulé');

	}

	/** Le même envoi rejoué, à un autre prix ou avec un article de plus : l'article posé garde son id et son prix. */
	public function testAReplayedAdditionKeepsTheItem(): void {

		$eSaleMarket = $this->createMarketSold();
		$eProduct = $this->createProduct('Radis oublié');
		$lines = [$this->getLine($eProduct), $this->getLine()];

		$first = $this->add($eSaleMarket, $lines);
		$this->assertEquals([200, 3], [$first['status'], count($first['body']['items'] ?? [])], json_encode($first['body']));

		$items = $this->readItems($eSaleMarket);

		$second = $this->add($eSaleMarket, $lines);
		$this->assertEquals([200, $first['body']['items']], [$second['status'], $second['body']['items'] ?? NULL], 'le renvoi rend les mêmes articles');
		$this->assertEquals($items, $this->readItems($eSaleMarket), 'et n\'écrit rien');

		$other = $this->add($eSaleMarket, [
			$this->getLine($eProduct, ['unitPrice' => 9.0]),
			$this->getLine(more: ['name' => 'CONFITURE DU DECOR', 'unitPrice' => 9.0]),
			$this->getLine($this->createProduct('Navet oublié'), ['unitPrice' => 2.0]),
		]);

		$this->assertEquals([200, 4], [$other['status'], count($other['body']['items'] ?? [])], 'seul le produit absent s\'ajoute : '.json_encode($other['body']));
		$this->assertEquals([4.5, 4.5, 2.0], array_column(array_slice($other['body']['items'], 1), 'unitPrice'), 'les articles déjà là gardent leur prix');
		$this->assertEquals($items, array_slice($this->readItems($eSaleMarket), 0, 3, TRUE), 'et rien d\'eux ne change');

		$name = $this->add($eSaleMarket, [$this->getLine(more: ['name' => 'Miel du décor'])]);
		$this->assertEquals([200, 5], [$name['status'], count($name['body']['items'] ?? [])], 'un autre nom sans produit s\'ajoute : '.json_encode($name['body']));

	}

	public function testTheSameItemTwiceInACallIsRefused(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eProduct = $this->createProduct('Radis oublié');

		$response = $this->assertNothingAdded(400, ['Sale::productsList.repeated'], $eSaleMarket, [$this->getLine($eProduct), $this->getLine(), $this->getLine($eProduct, ['unitPrice' => 2.0])], 'un produit envoyé deux fois');
		$this->assertTrue(str_starts_with($response['body'][0]['message'], 'productsList[2] '), 'le refus nomme la seconde ligne : '.$response['body'][0]['message']);

		$this->assertNothingAdded(400, ['Sale::productsList.repeated'], $eSaleMarket, [$this->getLine(), $this->getLine(more: ['name' => 'CONFITURE DU DECOR'])], 'un nom envoyé deux fois, sans accent');

		$response = $this->add($eSaleMarket, [$this->getLine(), $this->getLine(more: ['name' => 'Confiture du décor, 2'])]);
		$this->assertEquals([200, 3], [$response['status'], count($response['body']['items'] ?? [])], 'deux noms différents s\'ajoutent : '.json_encode($response['body']));

	}

	/**
	 * Deux noms sont le même article quand la colonne `name` les tient pour égaux, et MySQL seul le dit : casse, accents,
	 * espaces de fin, ligatures, ponctuation, emoji. Le jeu s'écrit dans un marché témoin, nom par nom, et chacun s'y cherche.
	 */
	public function testTheNamesAreComparedAsTheirColumn(): void {

		$names = [
			'Miel', 'MIEL', 'miel ', 'miél', 'mi el', "mi\u{a0}el", 'Miel.', 'Miel,', 'miel-', 'miels',
			'Œufs', 'œufs', 'oeufs', 'OEUFS', 'Straße', 'strase', 'strasse', 'æble', 'aeble', 'Çédille', 'cedille', 'ñora', 'nora',
			"e\u{301}pinard", 'épinard', 'epinard', "ﬁgue", 'figue', '½ pain', '1/2 pain', 'n°1', 'no1', "l'ail", 'l’ail', 'x²', 'x2',
			'🍅', '🥕', '🍅 tomate', '🥕 tomate', 'tomate', '🍅🍅', '🥕🍅', 'ø', 'o', 'Ł', 'l', 'ı', 'i', 'İ', 'Ω', 'ω', 'ώ', 'Д', 'д', 'カ', 'か', 'ガ', '100 %', '100 _', '100\\', '100"',
		];

		$eSaleWitness = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eItemWitness = Item::model()->select(['id'])->whereSale($eSaleWitness)->get();

		// Pour chaque nom, le premier du jeu que la colonne tient pour égal
		$first = [];

		foreach($names as $position => $name) {

			Item::model()->update($eItemWitness, ['name' => $name]);

			foreach($names as $positionPrevious => $namePrevious) {

				if($positionPrevious > $position) {
					break;
				}

				if(Item::model()->whereId($eItemWitness)->whereName($namePrevious)->exists()) {
					$first[$position] = $positionPrevious;
					break;
				}

			}

		}

		$repeated = array_keys(array_filter($first, fn(int $positionFirst, int $position): bool => $positionFirst !== $position, ARRAY_FILTER_USE_BOTH));
		$unique = array_values(array_unique($first));

		$this->assertTrue(count($repeated) > 10 and count($unique) > 20, 'le jeu porte des noms égaux et des noms différents : '.count($repeated).' et '.count($unique));

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$lines = array_map(fn(string $name) => $this->getLine(more: ['name' => $name]), $names);

		$response = $this->assertNothingAdded(400, array_fill(0, count($repeated), 'Sale::productsList.repeated'), $eSaleMarket, $lines, 'le jeu entier');
		$this->assertEquals($repeated, array_map(fn(array $error) => (int)substr($error['message'], strlen('productsList[')), $response['body']), 'les noms que MySQL tient pour égaux, et eux seuls');

		$response = $this->add($eSaleMarket, array_map(fn(int $position) => $lines[$position], $unique));
		$this->assertEquals([200, count($unique) + 1], [$response['status'], count($response['body']['items'] ?? [])], 'un article par nom différent : '.json_encode($response['body']));

		// Chaque nom retrouve ensuite l'article de son égal, et rien d'autre ne s'ajoute
		foreach($repeated as $position) {
			$response = $this->add($eSaleMarket, [$lines[$position]]);
			$this->assertEquals([200, count($unique) + 1], [$response['status'], count($response['body']['items'] ?? [])], $names[$position].' est déjà sur le marché');
		}

	}

	/** Le marché est tenu pendant l'ajout, et les encaissements l'attendent : sous son verrou, les articles se lisent en une fois. */
	public function testTheReplayReadsTheItemsOnce(): void {

		$count = function(int $number): int {

			$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
			$lines = array_map(fn(int $position) => $this->getLine(more: ['name' => 'Article '.$position]), range(1, $number));

			$this->assertEquals(200, $this->add($eSaleMarket, $lines)['status'], $number.' articles s\'ajoutent');

			$eSaleMarket = SaleLib::getById($eSaleMarket['id']);
			$cItem = ItemLib::buildFromInput($eSaleMarket, ['productsList' => $lines], TRUE, 'api');

			$before = $this->countReads();
			ItemLib::createCollectionUnderLock($eSaleMarket, $cItem, 'saleLockedApi', keepExisting: TRUE);

			return $this->countReads() - $before;

		};

		$this->assertEquals($count(2), $count(30), 'le renvoi de 30 articles fait autant de lectures que celui de 2');

	}

	/** Les lectures que MySQL a servies à cette connexion. */
	private function countReads(): int {
		return (int)Item::model()->pdo()->select('SHOW SESSION STATUS LIKE \'Com_select\'')->fetch()['Value'];
	}

	/** Chaque produit que l'écran ne propose pas est refusé sous son code, avec le rang de sa ligne, et la ligne d'avant n'entre pas. */
	public function testAProductTheScreenDoesNotOfferIsRefused(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eProduct = $this->createProduct('Radis oublié');

		$eProductForeign = $this->createProduct('Radis de F2', [
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2]),
			'unit' => NULL,
			'plant' => NULL,
			'profile' => \product\Product::OTHER,
		]);

		$eProductPrincipal = $this->createProduct('Courge à variantes');
		// Sans le Lib, qui créerait les variantes : seul compte ici le compteur que lit `Product::acceptSell()`
		\product\Product::model()->update($eProductPrincipal, ['variants' => 2]);

		$cases = [
			'd\'une autre structure' => [$eProductForeign, 'Item::product.loaded'],
			'inconnu' => [new \product\Product(['id' => 4000000000, 'name' => 'Inconnu']), 'Item::product.check'],
			'désactivé' => [$this->createProduct('Radis désactivé', ['status' => \product\Product::INACTIVE]), 'Item::product.offerable'],
			'réservé aux professionnels' => [$this->createProduct('Radis des professionnels', ['private' => FALSE, 'privatePrice' => NULL]), 'Item::product.offerable'],
			'à variantes' => [$eProductPrincipal, 'Item::product.sellable'],
		];

		foreach($cases as $case => [$eProductRefused, $code]) {

			$response = $this->assertNothingAdded(400, [$code, 'Sale::productsList.refused'], $eSaleMarket, [$this->getLine($eProduct), $this->getLine($eProductRefused)], 'un produit '.$case);
			$this->assertTrue(str_contains($response['body'][1]['message'], 'Corrigez productsList[1] '), 'un produit '.$case.' : le refus nomme la ligne, '.$response['body'][1]['message']);

		}

		$this->assertEquals(200, $this->add($eSaleMarket, [$this->getLine($eProduct)])['status'], 'témoin : la première ligne seule est acceptée');

	}

	public function testAnInvalidLineIsRefusedUnderItsField(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eProduct = $this->createProduct('Radis oublié');
		$eProductOther = $this->createProduct('Navet oublié');

		$cases = [
			'un prix null' => [['unitPrice' => NULL], ['Item::unitPrice.locked']],
			'un montant annoncé' => [['locked' => Item::NUMBER], ['Item::locked.market']],
			'un prix unitaire à calculer' => [['locked' => Item::UNIT_PRICE], ['Item::locked.market']],
			'un prix en lettres' => [['unitPrice' => 'cher'], ['Item::unitPrice.check']],
			'un taux de TVA qui n\'existe pas' => [['vatRate' => 7.0], ['Item::vatRate.legal']],
			'un taux de TVA null' => [['vatRate' => NULL], ['Item::vatRate.vat']],
		];

		foreach($cases as $case => [$more, $codes]) {

			$response = $this->assertNothingAdded(400, [...$codes, 'Sale::productsList.refused'], $eSaleMarket, [$this->getLine($eProductOther), $this->getLine($eProduct, $more)], $case);
			$this->assertTrue(str_contains(last($response['body'])['message'], 'productsList[1] '), $case.' : le refus nomme la ligne');

		}

		$response = $this->add($eSaleMarket, [array_diff_key($this->getLine($eProduct), ['unitPrice' => TRUE])]);
		$this->assertEquals([400, 'Item::unitPrice.locked'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un prix absent n\'est pas celui du produit : '.json_encode($response['body']));

		$this->assertNothingAdded(400, ['Sale::productsList.product'], $eSaleMarket, [array_diff_key($this->getLine($eProduct), ['product' => TRUE])], 'une ligne sans la clé product');
		$this->assertNothingAdded(400, ['Sale::productsList.object'], $eSaleMarket, ['radis'], 'une ligne qui n\'est pas un objet');
		$this->assertNothingAdded(400, ['property_not_written'], $eSaleMarket, [$this->getLine($eProduct, ['additional' => 'Botte'])], 'une clé que l\'ajout n\'écrit pas');
		$this->assertNothingAdded(400, ['property_unknown'], $eSaleMarket, [$this->getLine($eProduct, ['prix' => 2.0])], 'une clé inconnue');

	}

	public function testAnEmptyListAndATooLongOneAreRefused(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);

		$this->assertNothingAdded(400, ['Item::createEmpty'], $eSaleMarket, [], 'une liste vide');
		$this->assertNothingAdded(400, ['list_too_long'], $eSaleMarket, array_fill(0, 2001, ['product' => NULL]), 'une liste de 2 001 articles');

		$response = $this->callApi('PATCH', 'market/{id}/addProducts', get: ['id' => $eSaleMarket['id']]);
		$this->assertEquals([400, ['Item::createEmpty']], [$response['status'], array_column($response['body'], 'code')], 'un corps sans liste');

		$response = $this->callApi('PATCH', 'market/{id}/addProducts', body: ['productsList' => 'radis'], get: ['id' => $eSaleMarket['id']]);
		$this->assertEquals([400, ['Sale::productsList.list']], [$response['status'], array_column($response['body'], 'code')], 'une liste qui n\'en est pas une');

	}

	/** Le droit est celui de la page : qui vend ajoute, sans administrer. La clé doit porter l'écriture de la caisse. */
	public function testWhoCanAdd(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eProduct = $this->createProduct('Radis oublié');

		$addAs = fn(\user\User $eUser): array => $this->callAs($eUser, 'PATCH', 'market/{id}/addProducts', get: ['id' => $eSaleMarket['id']], body: ['productsList' => [$this->getLine($eProduct)]]);

		$before = $this->readItems($eSaleMarket);

		$this->assertRefused('user_not_allowed', 403, $addAs($this->getDecorUser(self::SELLER)), 'une personne qui ne gère pas les ventes');

		\api\ApiSetting::$devScopes = ['commercialisation.market:read'];
		$this->assertRefused('scope_not_allowed', 403, $this->add($eSaleMarket, [$this->getLine($eProduct)]), 'une clé en lecture');

		\api\ApiSetting::$devScopes = ['commercialisation.sales:read', 'commercialisation.sales:write'];
		$this->assertRefused('scope_not_allowed', 403, $this->add($eSaleMarket, [$this->getLine($eProduct)]), 'une clé des ventes sans la caisse');

		\api\ApiSetting::$devScopes = self::SCOPES;

		$this->assertEquals($before, $this->readItems($eSaleMarket), 'aucun refus n\'ajoute l\'article');

		$added = $addAs($this->getSeller(self::SELLER));
		$this->assertEquals([200, 2], [$added['status'], count($added['body']['items'] ?? [])], 'le vendeur ajoute : '.json_encode($added['body']));

	}

	public function testAMarketOfAnotherStructureIsNotFound(): void {

		$eSaleMarketForeign = $this->createMarketForeign(\structure\StructureLib::getById(\structure\FixtureLib::F2), self::KEY);

		$this->assertRefused('not_found', 404, $this->add($eSaleMarketForeign, [$this->getLine($this->getProduct())]), 'le marché de F2');
		$this->assertEquals([], $this->readItems($eSaleMarketForeign), 'et il ne reçoit rien');

		$eSale = $this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::DRAFT]);
		$this->assertRefused('not_found', 404, $this->add($eSale, [$this->getLine($this->getProduct())]), 'une vente qui n\'est pas un marché');

	}

	/** L'écran du marché ajoute toujours ses articles par sa page, et y refuse un produit déjà proposé. */
	public function testThePageAddsAndRefusesADuplicate(): void {

		$eSaleMarket = $this->createMarketSold();
		$eProduct = $this->createProduct('Radis oublié');
		$totals = $this->readTotals($eSaleMarket);

		$input = $this->getPageInput($eSaleMarket['id'], $this->getLine($eProduct));

		$thrown = $this->replayPost('selling/item:doCreateCollection', $input);

		$this->assertTrue($thrown instanceof \ReloadAction, $this->describeThrown($thrown));

		$items = $this->readItems($eSaleMarket);

		$this->assertEquals([2, $eProduct['id'], 4.5], [count($items), last($items)['product'], last($items)['unitPrice']], 'l\'article est ajouté');
		$this->assertEquals($totals, $this->readTotals($eSaleMarket), 'les totaux du marché ne bougent pas');

		$thrown = $this->replayPost('selling/item:doCreateCollection', $input);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Item::createDuplicateProductMarket'), 'le même produit est refusé : '.$this->describeThrown($thrown));
		$this->assertEquals($items, $this->readItems($eSaleMarket), 'et rien n\'est ajouté');

	}

}
?>

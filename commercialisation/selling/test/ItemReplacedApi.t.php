<?php
namespace selling;

/**
 * Une valeur que la ligne d'une vente ne garde pas est refusée par l'API sous le nom de son champ, au lieu d'être
 * écartée derrière un 200 ou un 201 : un label ou un conditionnement sur un service, un montant, une quantité ou un prix
 * unitaire que le calcul de la ligne remplace. La ligne lue rend `locked`, qui dit laquelle des trois se calcule.
 *
 * L'application de caisse installée envoie toutes les colonnes d'une ligne pour créer un marché, recopiées d'un produit
 * ou de l'article d'un autre marché, sans savoir lesquelles la ligne gardera. Une version installée ne se corrige pas :
 * ses corps, relevés dans son code le 2026-12-22, passent tels quels.
 *
 * Lancement : dev/test package=selling file=ItemReplacedApi
 */
class ItemReplacedApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** Le corps par lequel l'application de caisse crée un marché : toujours en vente directe, catalogues à null. */
	private function createMarketByTill(array $productsList, string $preparationStatus = Sale::DRAFT): array {

		return $this->callApi('POST', 'market', body: [
			'customer' => $this->getCustomerOther()['id'],
			'deliveredAt' => \Clock::date(),
			'source' => 'sale-direct',
			'catalogs' => NULL,
			'productsList' => $productsList,
			'preparationStatus' => $preparationStatus,
		]);

	}

	/**
	 * La ligne que l'application tire d'un produit gardé sur l'appareil : labels toujours vides, unité et mention bio du
	 * produit quel que soit son type, taux toujours envoyé.
	 */
	private function getItemOfTillProduct(\product\Product $eProduct, string $nature, float $vatRate = 5.5): array {

		return [
			'product' => $eProduct['id'],
			'nature' => $nature,
			'organic' => $eProduct['organic'],
			'qualities' => [],
			'name' => $eProduct['name'],
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => $eProduct['unit']->empty() ? NULL : $eProduct['unit']['id'],
			'unitPrice' => $eProduct['privatePrice'],
			'unitPriceInitial' => NULL,
			'number' => NULL,
			'price' => NULL,
			'vatRate' => $vatRate,
		];

	}

	/** La ligne que l'application recopie de l'article d'un autre marché, champ par champ. */
	private function getItemOfTillMarket(array $item): array {

		return [
			'product' => $item['product'],
			'nature' => $item['nature'],
			'organic' => $item['organic'],
			'qualities' => $item['qualities'],
			'name' => $item['name'],
			'packaging' => $item['packaging'],
			'locked' => Item::PRICE,
			'unit' => $item['unit'],
			'unitPrice' => $item['unitPrice'],
			'unitPriceInitial' => $item['unitPriceInitial'],
			'number' => NULL,
			'price' => NULL,
			'vatRate' => $item['vatRate'],
		];

	}

	/** Un service vendu à l'heure : 359 produits de ce type ont une unité dans la copie de la production du 2026-12-22. */
	private function getProductService(): \product\Product {

		return $this->once('productService', fn() => $this->createProduct('Livraison du décor', [
			'profile' => \product\Product::SERVICE,
			'distribution' => NULL,
			'plant' => new \plant\Plant(),
			'unit' => $this->getUnitPiece(),
			'privatePrice' => 8.0,
		]));

	}

	private function getProductLabel(): \product\Product {

		return $this->once('productLabel', fn() => $this->createProduct('Carotte du décor', [
			'organic' => \product\Product::YES,
			'qualities' => new \Set(\product\Product::DEMETER),
		]));

	}

	/** Les lignes d'un marché telles que la base les garde, dans l'ordre où elles ont été envoyées. */
	private function readItems(int $market, array $properties): array {

		return Item::model()
			->select(['id', ...$properties])
			->whereSale($market)
			->whereIngredientOf(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Item $eItem) => $eItem->extracts($properties));

	}

	/** Un taux part sur chaque ligne, que la structure ait la TVA ou non : l'application ne le sait pas. */
	public function testTillMarketWithoutVatIsCreated(): void {

		$hasVat = $this->eStructure->conf()['hasVat'];

		$this->eStructure->conf()['hasVat'] = FALSE;

		try {

			$create = $this->createMarketByTill([
				$this->getItemOfTillProduct($this->getProduct(), Item::GOOD),
				$this->getItemOfTillProduct($this->getProductService(), Item::SERVICE, 20.0),
			]);

		} finally {
			$this->eStructure->conf()['hasVat'] = $hasVat;
		}

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(FALSE, $create['body']['hasVat'] ?? NULL, 'témoin : le marché est sans TVA');
		$this->assertEquals([['vatRate' => 0.0], ['vatRate' => 0.0]], $this->readItems($create['body']['id'], ['vatRate']));

	}

	/** Un service tiré d'un produit part avec l'unité de sa fiche, et la garde. */
	public function testTillServiceOfProductIsCreated(): void {

		$eProduct = $this->getProductService();

		$create = $this->createMarketByTill([$this->getItemOfTillProduct($eProduct, Item::SERVICE)]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		[$item] = $this->readItems($create['body']['id'], ['nature', 'organic', 'unit', 'packaging', 'vatRate']);

		$this->assertEquals([Item::SERVICE, Item::NO, NULL, 5.5], [$item['nature'], $item['organic'], $item['packaging'], $item['vatRate']]);
		$this->assertTrue($item['unit']->is($this->getUnitPiece()), 'la ligne porte l\'unité de la fiche');

	}

	/** Une unité supprimée après que l'appareil a relevé les produits, et une unité d'une autre structure. */
	private function getUnitsUnknown(): array {

		$eUnitDeleted = $this->once('unitDeleted', function() {

			$eUnit = $this->createUnit('effacée '.substr(uniqid(), -6));

			\product\UnitLib::delete($eUnit);

			return $eUnit;

		});

		$this->assertFalse(\product\Unit::model()->exists($eUnitDeleted), 'témoin : l\'unité supprimée n\'existe plus');
		$this->assertFalse($this->getUnitForeign()['structure']->is($this->eStructure), 'témoin : l\'unité étrangère est d\'une autre structure');

		return ['supprimée' => $eUnitDeleted['id'], 'étrangère' => $this->getUnitForeign()['id']];

	}

	/**
	 * L'appareil garde ses produits et recopie ce qu'il en connait : un service dont l'unité a été supprimée depuis, ou
	 * dont le label n'est plus au catalogue, part quand même, la ligne prenant ceux de la fiche. L'application ne sait pas
	 * corriger un refus. Une marchandise reste refusée.
	 */
	public function testTillServiceWithOutdatedSheetIsCreated(): void {

		$cases = array_map(fn(int $unit) => ['unit' => $unit], $this->getUnitsUnknown()) + [
			'label inconnu' => ['organic' => 'retired'],
			'liste de labels inconnus' => ['qualities' => [1 << 20]],
		];

		foreach($cases as $case => $override) {

			$create = $this->createMarketByTill([$override + $this->getItemOfTillProduct($this->getProductService(), Item::SERVICE)]);

			$this->assertEquals(201, $create['status'], $case.' : '.json_encode($create['body']));

			[$item] = $this->readItems($create['body']['id'], ['organic', 'qualities', 'unit']);

			$this->assertEquals([Item::NO, 0], [$item['organic'], $item['qualities']->get()], $case);
			$this->assertTrue($item['unit']->is($this->getUnitPiece()), $case.' : la ligne porte l\'unité de la fiche');

			$property = array_key_first($override);
			$good = $this->createMarketByTill([$override + $this->getItemOfTillProduct($this->getProduct(), Item::GOOD)]);

			$this->assertEquals([400, 'Item::'.$property.'.check'], [$good['status'], $good['body'][0]['code'] ?? NULL], $case.', marchandise : '.json_encode($good['body']));

		}

	}

	/** L'unité d'une autre structure, que rien ne juge sur un service tiré d'un produit, ne s'écrit par aucun chemin. */
	public function testForeignUnitIsNeverWritten(): void {

		$unit = $this->getUnitForeign()['id'];
		$item = ['unit' => $unit, 'number' => 1] + $this->getItemOfTillProduct($this->getProductService(), Item::SERVICE);
		$sale = $this->getSaleDraft()['id'];

		$eProductBasket = $this->createProduct('Panier du décor', [
			'profile' => \product\Product::COMPOSITION,
			'plant' => NULL,
			'unit' => NULL,
		]);

		$composition = $this->callApi('POST', 'composition', body: ['product' => $eProductBasket['id'], 'deliveredAt' => \Clock::date(), 'productsList' => [$item]]);

		$responses = [
			'composition' => $composition,
			'composition/{id}/addProducts' => $this->callApi('PATCH', 'composition/{id}/addProducts', body: ['productsList' => [$item]], get: ['id' => $composition['body']['id']]),
			'compositionItem' => $this->callApi('POST', 'compositionItem', body: ['composition' => $composition['body']['id']] + $item),
			'market' => $this->createMarketByTill([$item]),
			'sale' => $this->callApi('POST', 'sale', body: ['customer' => $this->getCustomerOther()['id'], 'deliveredAt' => \Clock::date(), 'productsList' => [$item], 'shipping' => NULL, 'preparationStatus' => Sale::DRAFT]),
			'saleItem' => $this->callApi('POST', 'saleItem', body: ['sale' => $sale] + $item),
			'sale/{id}/addProducts' => $this->callApi('PATCH', 'sale/{id}/addProducts', body: ['productsList' => [$item]], get: ['id' => $sale]),
		];

		foreach($responses as $route => $response) {
			$this->assertTrue(in_array($response['status'], [200, 201], TRUE), $route.' : '.json_encode($response['body']));
		}

		// Le formulaire d'ajout, qui poste une colonne par propriété
		$cItem = ItemLib::buildFromInput($this->getSaleDraft(), array_map(fn(mixed $value) => [$value], $item), TRUE);
		ItemLib::createCollection($this->getSaleDraft(), $cItem);

		$written = [
			'composition' => $this->readItems($composition['body']['id'], ['unit']),
			'market' => $this->readItems($responses['market']['body']['id'], ['unit']),
			'sale' => $this->readItems($responses['sale']['body']['id'], ['unit']),
			'saleDraft' => $this->readItems($sale, ['unit']),
		];

		$this->assertEquals(['composition' => 3, 'market' => 1, 'sale' => 1, 'saleDraft' => 3], array_map(count(...), $written), 'témoin : une ligne par chemin');

		foreach($written as $source => $items) {
			$this->assertEquals([$this->getUnitPiece()['id']], array_values(array_unique(array_map(fn(array $values) => $values['unit']['id'], $items))), $source);
		}

	}

	/** Un service saisi à la caisse n'a pas de produit, et part sans label ni unité. */
	public function testTillServiceWithoutProductIsCreated(): void {

		$create = $this->createMarketByTill([[
			'product' => NULL,
			'nature' => Item::SERVICE,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => 'Livraison à domicile',
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => 5.0,
			'unitPriceInitial' => NULL,
			'number' => NULL,
			'price' => NULL,
			'vatRate' => 20.0,
		]]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		[$item] = $this->readItems($create['body']['id'], ['name', 'nature', 'unitPrice', 'vatRate']);

		$this->assertEquals(['name' => 'Livraison à domicile', 'nature' => Item::SERVICE, 'unitPrice' => 5.0, 'vatRate' => 20.0], $item);

	}

	/** L'appareil ne garde pas les labels d'un produit : une liste vide n'efface pas ceux de la fiche. */
	public function testTillProductKeepsItsLabels(): void {

		$create = $this->createMarketByTill([$this->getItemOfTillProduct($this->getProductLabel(), Item::GOOD)]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		[$item] = $this->readItems($create['body']['id'], ['organic', 'qualities']);

		$this->assertEquals([Item::YES, \product\Product::DEMETER], [$item['organic'], $item['qualities']->get()]);

	}

	/** Un marché ouvert d'emblée met à zéro la quantité et le montant, que l'application envoie à null. */
	public function testTillMarketIsOpenedAndSells(): void {

		$create = $this->createMarketByTill([$this->getItemOfTillProduct($this->getProduct(), Item::GOOD)], Sale::CONFIRMED);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals(200, $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $create['body']['id']])['status']);

		$sale = $this->callApi('POST', 'marketSale', body: ['market' => $create['body']['id']]);

		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));

		$item = $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $sale['body']['id'],
			'parent' => $create['body']['items'][0]['id'],
			'locked' => Item::PRICE,
			'number' => 2,
			'unitPrice' => 2.7,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL,
		]);

		$this->assertEquals([201, 5.4], [$item['status'], $item['body']['price'] ?? NULL], json_encode($item['body']));

	}

	/** Les articles d'un marché, relus puis recopiés dans un autre, y restent ce qu'ils étaient. */
	public function testTillMarketCopiedFromAnotherIsCreated(): void {

		$source = $this->createMarketByTill([
			$this->getItemOfTillProduct($this->getProductLabel(), Item::GOOD),
			$this->getItemOfTillProduct($this->getProductService(), Item::SERVICE),
			[
				'product' => NULL,
				'nature' => Item::GOOD,
				'organic' => Item::YES,
				'qualities' => [Item::DEMETER],
				'name' => 'Bouquet garni',
				'unit' => $this->getUnitBunch()['id'],
			] + $this->getItemOfTillProduct($this->getProduct(), Item::GOOD),
		]);

		$this->assertEquals(201, $source['status'], json_encode($source['body']));

		$read = $this->callApi('GET', 'market/{id}', get: ['id' => $source['body']['id']])['body'];

		$this->assertEquals(3, count($read['items']), 'témoin : le marché recopié a trois articles');

		$copy = $this->createMarketByTill(array_map($this->getItemOfTillMarket(...), $read['items']));

		$this->assertEquals(201, $copy['status'], json_encode($copy['body']));

		$properties = ['name', 'nature', 'organic', 'packaging', 'unitPrice', 'vatRate'];

		$this->assertEquals($this->readItems($source['body']['id'], $properties), $this->readItems($copy['body']['id'], $properties));
		$this->assertEquals(array_column($read['items'], 'unit'), array_column($copy['body']['items'], 'unit'));
		$this->assertEquals(array_column($read['items'], 'qualities'), array_column($copy['body']['items'], 'qualities'));

	}

	/** Une ligne saisie à la main, telle qu'un logiciel l'envoie sur une vente ou un marché. */
	private function getItemByHand(array $override = []): array {

		return $override + [
			'product' => NULL,
			'nature' => Item::SERVICE,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => 'Prestation '.uniqid(),
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => 10.0,
			'unitPriceInitial' => NULL,
			'number' => 1,
			'price' => NULL,
			'vatRate' => 20.0,
		];

	}

	/** Une vente en préparation, que l'API modifie. */
	private function getSaleDraft(): Sale {
		return $this->once('saleDraft', fn() => $this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::DRAFT]));
	}

	private function createItemByApi(array $override = []): array {
		return $this->callApi('POST', 'saleItem', body: ['sale' => $this->getSaleDraft()['id']] + $this->getItemByHand($override));
	}

	/** Le refus nomme le champ, avec sa phrase et non celle de toutes les propriétés. */
	private function assertUnavailable(array $response, string $property, string $context): void {

		$this->assertEquals([400, 'Item::'.$property.'.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $context.' : '.json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][0]['message'] ?? NULL, $context.' : la phrase est celle du champ');

	}

	/** Ce qu'une ligne de service ne porte pas, avec la valeur qui le demande. */
	private function getServiceExtras(): array {

		return [
			'organic' => Item::YES,
			'qualities' => [Item::DEMETER],
			'packaging' => 6,
		];

	}

	/** Un service sans produit s'enregistrait sans le label ou le conditionnement envoyés, derrière un 201. */
	public function testServiceWithoutProductRefusesWhatItDrops(): void {

		$eSale = $this->getSaleDraft();

		foreach($this->getServiceExtras() as $property => $value) {

			$this->assertUnavailable($this->createItemByApi([$property => $value]), $property, 'saleItem '.$property);
			$this->assertUnavailable($this->createMarketByTill([$this->getItemByHand([$property => $value])]), $property, 'market '.$property);

		}

		$this->assertEquals([], $this->readItems($eSale['id'], ['name']), 'aucune ligne ne se crée');

		// Témoin : les mêmes champs passent sur une marchandise
		$create = $this->createItemByApi(['nature' => Item::GOOD] + $this->getServiceExtras());

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

	}

	/** Un service sans produit se vend à l'heure ou au kilomètre : la ligne garde l'unité envoyée, et refuse une étrangère. */
	public function testServiceWithoutProductKeepsItsUnit(): void {

		$unit = $this->getUnitKg()['id'];

		$create = $this->createItemByApi(['unit' => $unit]);
		$market = $this->createMarketByTill([$this->getItemByHand(['unit' => $unit])]);

		$this->assertEquals([201, 201], [$create['status'], $market['status']], json_encode([$create['body'], $market['body']]));

		foreach(['saleItem' => $this->getSaleDraft()['id'], 'market' => $market['body']['id']] as $route => $sale) {

			$items = $this->readItems($sale, ['nature', 'product', 'unit']);

			$this->assertEquals(1, count($items), $route);
			$this->assertEquals([Item::SERVICE, TRUE], [$items[0]['nature'], $items[0]['product']->empty()], $route.' : témoin, un service sans produit');
			$this->assertTrue($items[0]['unit']->is($this->getUnitKg()), $route.' : la ligne garde l\'unité envoyée');

		}

		foreach($this->getUnitsUnknown() as $case => $unknown) {

			$refused = $this->createItemByApi(['unit' => $unknown]);

			$this->assertEquals([400, 'Item::unit.check'], [$refused['status'], $refused['body'][0]['code'] ?? NULL], $case.' : '.json_encode($refused['body']));

		}

		$this->assertEquals(1, count($this->readItems($this->getSaleDraft()['id'], ['unit'])), 'une unité refusée ne crée aucune ligne');

	}

	/**
	 * Un service tiré d'un produit prend son label et son unité sur la fiche, quoi que la ligne envoie, y compris null :
	 * l'application de caisse recopie ceux qu'elle connait. Le conditionnement n'est pas sur la fiche, il se refuse.
	 */
	public function testServiceOfProductTakesItsSheet(): void {

		$product = ['product' => $this->getProductService()['id'], 'name' => NULL];

		$copied = $this->createItemByApi($product + ['organic' => Item::YES, 'qualities' => [Item::DEMETER], 'unit' => $this->getUnitKg()['id']]);
		$void = $this->createItemByApi($product + ['organic' => NULL, 'qualities' => NULL, 'unit' => NULL]);

		$this->assertEquals([201, 201], [$copied['status'], $void['status']], json_encode([$copied['body'], $void['body']]));

		foreach($this->readItems($this->getSaleDraft()['id'], ['organic', 'qualities', 'unit']) as $item) {
			$this->assertEquals([Item::NO, 0], [$item['organic'], $item['qualities']->get()]);
			$this->assertTrue($item['unit']->is($this->getUnitPiece()), 'la ligne porte l\'unité de la fiche');
		}

		$this->assertUnavailable($this->createItemByApi($product + ['packaging' => 6]), 'packaging', 'service tiré d\'un produit');

	}

	/** Des labels à null disent qu'une marchandise n'en a pas : la ligne s'enregistre sans label, au lieu d'être refusée. */
	public function testGoodAcceptsNullQualities(): void {

		$create = $this->createItemByApi(['nature' => Item::GOOD, 'qualities' => NULL]);

		$this->assertEquals([201, []], [$create['status'], $create['body']['qualities'] ?? NULL], json_encode($create['body']));

		[$item] = $this->readItems($this->getSaleDraft()['id'], ['qualities']);

		$this->assertEquals(0, $item['qualities']->get());

	}

	/** Un produit refusé est la seule erreur : dire en plus qu'un service sans produit n'a pas d'unité tromperait. */
	public function testRefusedProductIsTheOnlyError(): void {

		$eProduct = $this->createProduct('Service retiré du décor', ['profile' => \product\Product::SERVICE, 'distribution' => NULL, 'plant' => new \plant\Plant()]);

		\product\Product::model()->update($eProduct, ['status' => \product\Product::DELETED]);

		$extras = array_diff_key($this->getServiceExtras(), ['packaging' => NULL]);

		foreach([$extras, array_fill_keys(array_keys($extras), NULL)] as $properties) {

			$create = $this->createItemByApi(['product' => $eProduct['id']] + $properties);

			$this->assertEquals([400, ['Item::product.loaded']], [$create['status'], array_column($create['body'], 'code')], json_encode([$properties, $create['body']]));

		}

	}

	/** À la caisse, la vente est déjà faite : un conditionnement sur un service s'écarte sans refuser la ligne. */
	public function testTillSaleKeepsServiceWithPackaging(): void {

		$market = $this->createMarketByTill([$this->getItemByHand(['number' => NULL])], Sale::CONFIRMED);

		$this->assertEquals(201, $market['status'], json_encode($market['body']));
		$this->assertEquals(200, $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $market['body']['id']])['status']);

		$sale = $this->callApi('POST', 'marketSale', body: ['market' => $market['body']['id']]);

		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));

		foreach([3, '1,5'] as $packaging) {

			$item = $this->callApi('POST', 'marketSaleItem', body: [
				'sale' => $sale['body']['id'],
				'parent' => $market['body']['items'][0]['id'],
				'locked' => Item::PRICE,
				'number' => 2,
				'unitPrice' => 10.0,
				'unitPriceInitial' => NULL,
				// Le montant faux d'une caisse se juge sur la vente entière, pas sur la ligne
				'price' => 999.0,
				'packaging' => $packaging,
			]);

			$this->assertEquals([201, 20.0], [$item['status'], $item['body']['price'] ?? NULL], $packaging.' : '.json_encode($item['body']));
			$this->assertEquals(NULL, Item::model()->whereId($item['body']['id'])->getValue('packaging'), $packaging.' : le service reste sans conditionnement');

		}

	}

	/** Un marché n'a pas de montant par ligne : celui d'un marché passé, recopié avec le reste, s'écarte sans refuser la ligne. */
	public function testMarketAcceptsPriceOnItsItems(): void {

		$create = $this->createMarketByTill([$this->getItemByHand(['number' => 3, 'price' => 999.0])]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals([['unitPrice' => 10.0, 'price' => NULL]], $this->readItems($create['body']['id'], ['unitPrice', 'price']));

	}

	/** Un montant qui ne correspond pas au prix et à la quantité était recalculé derrière un 201. */
	public function testCreateRefusesWrongPrice(): void {

		$line = ['number' => 3, 'unitPrice' => 1.5];

		$this->assertUnavailable($this->createItemByApi($line + ['price' => 10.0]), 'price', 'montant faux');
		$this->assertUnavailable($this->createItemByApi($line + ['price' => 4.52]), 'price', 'deux centimes');
		$this->assertUnavailable($this->createItemByApi($line + ['nature' => Item::GOOD, 'packaging' => 2, 'price' => 4.5]), 'price', 'montant sans le conditionnement');

		$this->assertEquals([], $this->readItems($this->getSaleDraft()['id'], ['price']), 'aucune ligne ne se crée');

		foreach([4.5, NULL, 4.51, 4.49] as $price) {

			$create = $this->createItemByApi($line + ['price' => $price]);

			$this->assertEquals([201, 4.5], [$create['status'], $create['body']['price'] ?? NULL], json_encode([$price, $create['body']]));

		}

		// La quantité ou le prix unitaire se déduit du montant : aucun montant n'est faux
		foreach([Item::NUMBER => ['number' => NULL, 'unitPrice' => 1.5], Item::UNIT_PRICE => ['number' => 3, 'unitPrice' => NULL]] as $locked => $properties) {

			$create = $this->createItemByApi(['locked' => $locked, 'price' => 10.0] + $properties);

			$this->assertEquals([201, 10.0], [$create['status'], $create['body']['price'] ?? NULL], $locked.' : '.json_encode($create['body']));

		}

	}

	/** Un facteur refusé suffit à dire l'erreur : le montant, qu'on ne sait plus calculer, n'en ajoute pas une. */
	public function testWrongFactorIsTheOnlyError(): void {

		foreach(['number' => NULL, 'unitPrice' => NULL, 'packaging' => 'colis', 'locked' => 'total'] as $property => $value) {

			$create = $this->createItemByApi([$property => $value, 'nature' => Item::GOOD, 'price' => 999.0]);

			$codes = array_unique(array_map(fn(array $error) => explode('.', $error['code'])[0], $create['body']));

			$this->assertEquals([400, ['Item::'.$property]], [$create['status'], $codes], json_encode($create['body']));

		}

	}

	/** Une ligne relue puis renvoyée avec une autre quantité porte encore l'ancien montant, que la vente recalcule. */
	public function testUpdateAcceptsReadPrice(): void {

		$create = $this->createItemByApi(['number' => 3, 'unitPrice' => 1.5]);

		$this->assertEquals([201, 4.5], [$create['status'], $create['body']['price'] ?? NULL], json_encode($create['body']));

		$body = [
			'properties' => ['locked', 'number', 'unitPrice', 'unitPriceInitial', 'price'],
			'locked' => Item::PRICE, 'number' => 5, 'unitPrice' => 1.5, 'unitPriceInitial' => NULL,
		];

		$get = ['id' => $create['body']['id']];

		$wrong = $this->callApi('PUT', 'saleItem/{id}', body: $body + ['price' => 9.0], get: $get);

		$this->assertUnavailable($wrong, 'price', 'montant faux');
		$this->assertEquals([['number' => 3.0, 'price' => 4.5]], $this->readItems($this->getSaleDraft()['id'], ['number', 'price']), 'rien ne s\'écrit');

		$update = $this->callApi('PUT', 'saleItem/{id}', body: $body + ['price' => 4.5], get: $get);

		$this->assertEquals([200, 5.0, 7.5], [$update['status'], $update['body']['number'] ?? NULL, $update['body']['price'] ?? NULL], json_encode($update['body']));

		// Le montant seul ne change rien à une ligne dont il se calcule
		$alone = $this->callApi('PUT', 'saleItem/{id}', body: ['properties' => ['price'], 'price' => 12.0], get: $get);

		$this->assertUnavailable($alone, 'price', 'montant seul');

		// Ce que le message de refus dit d'envoyer
		$calculated = $this->callApi('PUT', 'saleItem/{id}', body: ['properties' => ['locked', 'price'], 'locked' => Item::PRICE, 'price' => NULL], get: $get);

		$this->assertEquals([200, 7.5], [$calculated['status'], $calculated['body']['price'] ?? NULL], json_encode($calculated['body']));

	}

	/** Une ligne de marchandise du décor au cadenas donné : 10 € à 2 € l'unité, soit cinq unités. */
	private function createItemLocked(string $locked, array $override = []): array {

		$create = $this->createItemByApi($override + ['nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => $locked] + [
			Item::NUMBER => ['number' => NULL, 'unitPrice' => 2.0, 'price' => 10.0],
			Item::UNIT_PRICE => ['number' => 5, 'unitPrice' => NULL, 'price' => 10.0],
			Item::PRICE => ['number' => 5, 'unitPrice' => 2.0, 'price' => NULL],
		][$locked]);

		$this->assertEquals([201, 5.0, 2.0, 10.0], [$create['status'], $create['body']['number'] ?? NULL, $create['body']['unitPrice'] ?? NULL, $create['body']['price'] ?? NULL], $locked.' : '.json_encode($create['body']));

		return $create['body'];

	}

	/** Une quantité envoyée avec un montant et un prix unitaire qui en donnent une autre était recalculée derrière un 201. */
	public function testCreateRefusesWrongNumberOrUnitPrice(): void {

		$number = ['nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => Item::NUMBER, 'unitPrice' => 3.0, 'price' => 10.0];
		$unitPrice = ['nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => Item::UNIT_PRICE, 'number' => 3, 'price' => 10.0];

		$this->assertUnavailable($this->createItemByApi(['number' => 99] + $number), 'number', 'quantité fausse');
		$this->assertUnavailable($this->createItemByApi(['number' => 3.35] + $number), 'number', 'deux centièmes');
		$this->assertUnavailable($this->createItemByApi(['number' => 3.33, 'packaging' => 2] + $number), 'number', 'quantité sans le conditionnement');
		$this->assertUnavailable($this->createItemByApi(['number' => 99, 'price' => '10,00'] + $number), 'number', 'montant à la française');
		$this->assertUnavailable($this->createItemByApi(['unitPrice' => 99.0] + $unitPrice), 'unitPrice', 'prix unitaire faux');
		$this->assertUnavailable($this->createItemByApi(['unitPrice' => 3.36] + $unitPrice), 'unitPrice', 'deux centimes');
		$this->assertUnavailable($this->createItemByApi(['unitPrice' => 3.33, 'packaging' => 2] + $unitPrice), 'unitPrice', 'prix unitaire sans le conditionnement');

		$add = $this->callApi('PATCH', 'sale/{id}/addProducts', body: ['productsList' => [$this->getItemByHand(['number' => 99] + $number)]], get: ['id' => $this->getSaleDraft()['id']]);

		$this->assertUnavailable($add, 'number', 'article d\'une liste');

		$this->assertEquals([], $this->readItems($this->getSaleDraft()['id'], ['number']), 'aucune ligne ne se crée');

		foreach([NULL, 3.33, 3.3333, 3.34] as $value) {

			$create = $this->createItemByApi(['number' => $value] + $number);

			$this->assertEquals([201, 3.33], [$create['status'], $create['body']['number'] ?? NULL], json_encode([$value, $create['body']]));

		}

		foreach([NULL, 3.3333, 3.33, 3.34] as $value) {

			$create = $this->createItemByApi(['unitPrice' => $value] + $unitPrice);

			$this->assertEquals([201, 3.3333], [$create['status'], $create['body']['unitPrice'] ?? NULL], json_encode([$value, $create['body']]));

		}

		// Un colisage entre dans le calcul
		$create = $this->createItemByApi(['number' => 1.67, 'packaging' => 2] + $number);

		$this->assertEquals([201, 1.67], [$create['status'], $create['body']['number'] ?? NULL], json_encode($create['body']));

	}

	/** Le client changeait la quantité d'un article vendu au montant : la réponse disait 200 et la quantité restait la même. */
	public function testUpdateRefusesNumberOrUnitPriceAlone(): void {

		foreach([Item::NUMBER => ['number', 7, [7.0, 2.0, 14.0]], Item::UNIT_PRICE => ['unitPrice', 3.0, [5.0, 3.0, 15.0]]] as $locked => [$property, $value, $expected]) {

			$item = $this->createItemLocked($locked);
			$put = fn(array $values) => $this->callApi('PUT', 'saleItem/{id}', body: ['properties' => array_keys($values)] + $values, get: ['id' => $item['id']]);
			$read = fn() => Item::model()->select(['number', 'unitPrice', 'price'])->whereId($item['id'])->get()->extracts(['number', 'unitPrice', 'price']);

			$this->assertUnavailable($put([$property => $value]), $property, $locked);
			$this->assertEquals(['number' => 5.0, 'unitPrice' => 2.0, 'price' => 10.0], $read(), $locked.' : rien ne s\'écrit');

			// La valeur enregistrée ne demande rien
			$this->assertEquals(200, $put([$property => $item[$property]])['status'], $locked.' : la valeur lue passe');
			$this->assertEquals(['number' => 5.0, 'unitPrice' => 2.0, 'price' => 10.0], $read(), $locked);

			// Ce que le message de refus dit d'envoyer
			$this->assertEquals(200, $put(['locked' => $locked, $property => NULL])['status'], $locked.' : null laisse calculer');
			$this->assertEquals(['number' => 5.0, 'unitPrice' => 2.0, 'price' => 10.0], $read(), $locked);

			$this->assertEquals(200, $put(['locked' => Item::PRICE, $property => $value])['status'], $locked.' : le montant suit');
			$this->assertEquals($expected, array_values($read()), $locked);

		}

	}

	/** Un montant changé avec la quantité relue : la vente recalcule la quantité, que le client renvoie avec le reste. */
	public function testUpdateAcceptsReadNumber(): void {

		$item = $this->createItemLocked(Item::NUMBER);
		$body = ['properties' => ['locked', 'number', 'unitPrice', 'unitPriceInitial', 'price'], 'locked' => Item::NUMBER, 'unitPrice' => 2.0, 'unitPriceInitial' => NULL, 'price' => 14.0];

		$wrong = $this->callApi('PUT', 'saleItem/{id}', body: $body + ['number' => 6], get: ['id' => $item['id']]);

		$this->assertUnavailable($wrong, 'number', 'ni la quantité lue, ni celle du calcul');

		$update = $this->callApi('PUT', 'saleItem/{id}', body: $body + ['number' => 5], get: ['id' => $item['id']]);

		$this->assertEquals([200, 7.0, 14.0], [$update['status'], $update['body']['number'] ?? NULL, $update['body']['price'] ?? NULL], json_encode($update['body']));

	}

	/** Un facteur illisible suffit à dire l'erreur : la quantité et le prix, qu'on ne sait plus calculer, n'en ajoutent pas une. */
	public function testWrongFactorOfADeducedValueIsTheOnlyError(): void {

		foreach([
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => 'dix'], 'price'],
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => NULL], 'price'],
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => 99999999.0], 'price'],
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => 10.0, 'unitPrice' => 0], 'unitPrice'],
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => 10.0, 'unitPrice' => 9999999.0], 'unitPrice'],
			[['locked' => Item::NUMBER, 'number' => 99, 'price' => 10.0, 'packaging' => 'colis'], 'packaging'],
			[['locked' => Item::UNIT_PRICE, 'unitPrice' => 99.0, 'price' => 'dix'], 'price'],
			[['locked' => Item::UNIT_PRICE, 'unitPrice' => 99.0, 'price' => 10.0, 'number' => 'trois'], 'number'],
			[['locked' => Item::UNIT_PRICE, 'unitPrice' => 99.0, 'price' => 10.0, 'number' => 0], 'number'],
		] as [$values, $property]) {

			$create = $this->createItemByApi($values + ['nature' => Item::GOOD, 'vatRate' => 5.5]);

			$codes = array_unique(array_map(fn(array $error) => explode('.', $error['code'])[0], $create['body']));

			$this->assertEquals([400, ['Item::'.$property]], [$create['status'], $codes], json_encode([$values, $create['body']]));

		}

		// Un prix que seul le type du produit refuse
		$eProduct = $this->createProduct('Panier du décor', ['profile' => \product\Product::BASKET, 'plant' => NULL, 'unit' => NULL, 'pro' => FALSE, 'proPrice' => NULL]);

		$this->assertEquals(201, $this->callApi('POST', 'composition', body: ['product' => $eProduct['id'], 'deliveredAt' => \Clock::date(), 'productsList' => []])['status']);

		$create = $this->createItemByApi(['product' => $eProduct['id'], 'nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => Item::NUMBER, 'number' => 99, 'unitPrice' => -2.0, 'price' => 10.0]);

		$this->assertEquals([400, ['Item::unitPrice.basket']], [$create['status'], array_column($create['body'], 'code')], json_encode($create['body']));

	}

	/** À la caisse, la vente est déjà faite, et un marché n'a pas de montant : la quantité et le prix n'y sont pas jugés. */
	public function testTillKeepsWrongNumberAndUnitPrice(): void {

		$market = $this->createMarketByTill([$this->getItemByHand(['locked' => Item::NUMBER, 'number' => 99, 'unitPrice' => 2.0, 'price' => 10.0])], Sale::CONFIRMED);

		$this->assertEquals(201, $market['status'], json_encode($market['body']));
		$this->assertEquals(200, $this->callApi('PATCH', 'market/{id}/open', get: ['id' => $market['body']['id']])['status']);

		$sale = $this->callApi('POST', 'marketSale', body: ['market' => $market['body']['id']]);

		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));

		foreach([
			[['locked' => Item::NUMBER, 'number' => 99, 'unitPrice' => 2.0], [5.0, 2.0, 10.0]],
			[['locked' => Item::UNIT_PRICE, 'number' => 4, 'unitPrice' => 99.0], [4.0, 2.5, 10.0]],
		] as [$values, $expected]) {

			$item = $this->callApi('POST', 'marketSaleItem', body: $values + [
				'sale' => $sale['body']['id'],
				'parent' => $market['body']['items'][0]['id'],
				'unitPriceInitial' => NULL,
				'price' => 10.0,
				'packaging' => NULL,
			]);

			$this->assertEquals([201, $expected], [$item['status'], [$item['body']['number'] ?? NULL, $item['body']['unitPrice'] ?? NULL, $item['body']['price'] ?? NULL]], json_encode($item['body']));

		}

	}

	/** L'écran calcule la valeur dans le navigateur, à l'arrondi près : il n'est pas jugé. */
	public function testScreenIsNotJudgedOnNumber(): void {

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($this->getSaleDraft(), array_map(fn(mixed $value) => [$value], $this->getItemByHand(['locked' => Item::NUMBER, 'number' => 99, 'unitPrice' => 2.0, 'price' => 10.0])), TRUE);

		$this->assertEquals([], array_column($fw->get(), 1));

		ItemLib::createCollection($this->getSaleDraft(), $cItem);

		$this->assertEquals([['number' => 5.0, 'unitPrice' => 2.0, 'price' => 10.0]], $this->readItems($this->getSaleDraft()['id'], ['number', 'unitPrice', 'price']));

	}

	/** Un article lu se renvoie tel quel. Sans `locked`, son montant de 5,50 € était refusé, ou devenait 6 € sous un autre cadenas. */
	public function testReadItemIsSentBack(): void {

		$sale = $this->createItemByApi(['nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => Item::NUMBER, 'number' => NULL, 'unitPrice' => 100.0, 'price' => 5.5]);

		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));

		$eProduct = $this->createProduct('Panier du décor', ['profile' => \product\Product::COMPOSITION, 'plant' => NULL, 'unit' => NULL, 'pro' => FALSE, 'proPrice' => NULL]);

		$composition = $this->callApi('POST', 'composition', body: ['product' => $eProduct['id'], 'deliveredAt' => \Clock::date(), 'productsList' => []]);

		$this->assertEquals(201, $composition['status'], json_encode($composition['body']));

		$ingredient = $this->callApi('POST', 'compositionItem', body: ['composition' => $composition['body']['id']] + $this->getItemByHand([
			'product' => $this->getProduct()['id'], 'nature' => Item::GOOD, 'vatRate' => 5.5, 'locked' => Item::NUMBER, 'number' => NULL, 'unitPrice' => 100.0, 'price' => 5.5
		]));

		$this->assertEquals(201, $ingredient['status'], json_encode($ingredient['body']));

		foreach(['saleItem' => $sale['body']['id'], 'compositionItem' => $ingredient['body']['id']] as $resource => $id) {

			$read = $this->callApi('GET', $resource.'/{id}', get: ['id' => $id])['body'];

			$this->assertEquals([Item::NUMBER, 0.06, 5.5], [$read['locked'] ?? NULL, $read['number'], $read['price']], $resource.' : '.json_encode($read));

			$update = $this->callApi('PUT', $resource.'/{id}', body: $read, get: ['id' => $id]);

			$this->assertEquals([200, $read], [$update['status'], $update['body']], $resource);
			$this->assertEquals(5.5, Item::model()->whereId($id)->getValue('price'), $resource);

		}

	}

	/** Un article de marché n'a pas de valeur calculée : ce que l'application de caisse lit ne change pas. */
	public function testMarketItemHasNoLocked(): void {

		$market = $this->createMarketByTill([$this->getItemByHand()]);

		$this->assertEquals(201, $market['status'], json_encode($market['body']));

		$list = $this->callApi('GET', 'market/{id}/itemsList', get: ['id' => $market['body']['id']])['body']['list'];

		$this->assertEquals([1, 1], [count($market['body']['items']), count($list)]);
		$this->assertFalse(array_key_exists('locked', $market['body']['items'][0]));
		$this->assertFalse(array_key_exists('locked', $list[0]));

		$this->createItemByApi();

		$sale = $this->callApi('GET', 'sale/{id}', get: ['id' => $this->getSaleDraft()['id']])['body'];

		$this->assertEquals([Item::PRICE], array_column($sale['items'], 'locked'), 'témoin : un article de vente le rend');

	}

}
?>

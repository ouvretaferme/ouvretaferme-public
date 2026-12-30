<?php
namespace product;

/**
 * Un prix sur un canal fermé, ou un conditionnement professionnel sur un type de produit qui n'en a pas, était effacé
 * derrière un 200 ou un 201 : il est maintenant refusé sous le nom de son champ.
 *
 * L'application de caisse installée crée et modifie des produits par ces routes : elle renvoie le prix d'un canal fermé
 * tel qu'elle l'a lu, à null.
 *
 * Lancement : dev/test package=product file=ProductReplacedApi
 */
class ProductReplacedApiTest extends \catalog\CatalogFixtureTest {

	const CHANNELS = [
		'pro' => ['proPrice', 'proPriceInitial'],
		'private' => ['privatePrice', 'privatePriceInitial'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	private function createByApi(array $values): array {

		return $this->callApi('POST', 'product', body: $values + [
			'unit' => NULL, 'name' => 'Produit du décor '.uniqid(), 'category' => NULL, 'profile' => Product::OTHER,
			'reference' => NULL, 'compositionVisibility' => NULL, 'plant' => NULL,
			'variety' => NULL, 'packaging' => NULL, 'ingredients' => NULL,
			'frozen' => NULL, 'allergens' => NULL, 'distribution' => Product::PRODUCTION, 'origin' => NULL,
			'additional' => NULL, 'description' => NULL, 'organic' => Product::NO, 'qualities' => [],
			'duplicateOf' => NULL, 'pro' => TRUE, 'private' => TRUE,
			'proPrice' => 2.0, 'proPriceDiscount' => NULL, 'proPackaging' => NULL, 'privatePrice' => 3.0,
			'privatePriceDiscount' => NULL, 'vat' => 'FR_VAT_NORMAL',
			'proAccountNumber' => NULL, 'privateAccountNumber' => NULL
		]);

	}

	private function readChannels(int $id): array {

		$properties = ['pro', 'proPrice', 'private', 'privatePrice'];

		return Product::model()->select($properties)->whereId($id)->get()->extracts($properties);

	}

	/** Le client croyait le prix enregistré en attendant d'ouvrir le canal. */
	public function testCreateRefusesPriceOfClosedChannel(): void {

		$before = Product::model()->whereStructure($this->eStructure)->count();

		foreach(self::CHANNELS as $channel => [$price]) {

			$response = $this->createByApi([$channel => FALSE]);

			$this->assertEquals([400, 'Product::'.$price.'.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $channel.' : '.json_encode($response['body']));
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $price]), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

		}

		$this->assertEquals($before, Product::model()->whereStructure($this->eStructure)->count(), 'aucun produit ne se crée');

		foreach(self::CHANNELS as $channel => [$price]) {

			$response = $this->createByApi([$channel => FALSE, $price => NULL]);

			$this->assertEquals(201, $response['status'], $channel.' : '.json_encode($response['body']));

		}

	}

	public function testUpdateRefusesPriceOfClosedChannel(): void {

		foreach(self::CHANNELS as $channel => [$price, $priceInitial]) {

			$create = $this->createByApi([]);

			$this->assertEquals(201, $create['status'], json_encode($create['body']));

			$id = $create['body']['id'];
			$before = $this->readChannels($id);

			$put = fn(float $value): array => $this->callApi('PUT', 'product/{id}', body: ['properties' => [$channel, $price, $priceInitial], $channel => FALSE, $price => $value, $priceInitial => NULL], get: ['id' => $id]);

			$response = $put(9.5);

			$this->assertEquals([400, 'Product::'.$price.'.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $channel.' : '.json_encode($response['body']));
			$this->assertEquals($before, $this->readChannels($id), 'rien ne s\'écrit');

			// Le prix relu accompagne la fermeture du canal, et s'efface avec lui
			$response = $put($before[$price]);

			$this->assertEquals(200, $response['status'], $channel.' : '.json_encode($response['body']));
			$this->assertEquals(array_replace($before, [$channel => FALSE, $price => NULL]), $this->readChannels($id));

		}

	}

	public function testServiceRefusesProPackaging(): void {

		$service = ['profile' => Product::SERVICE, 'distribution' => NULL];

		$response = $this->createByApi(['proPackaging' => 6.0] + $service);

		$this->assertEquals([400, 'Product::proPackaging.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'proPackaging']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

		$create = $this->createByApi($service);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$response = $this->callApi('PUT', 'product/{id}', body: ['properties' => ['proPackaging'], 'proPackaging' => 6.0], get: ['id' => $create['body']['id']]);

		$this->assertEquals([400, 'Product::proPackaging.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

		// Un type qui se conditionne garde le sien
		$response = $this->createByApi(['profile' => Product::PRODUCT, 'proPackaging' => 6.0]);

		$this->assertEquals([201, 6.0], [$response['status'], $response['body']['proPackaging'] ?? NULL], json_encode($response['body']));

	}

	/** Les corps que l'application de caisse installée envoie : le canal professionnel fermé, son prix à null. */
	public function testTillCreatesAndSellsProduct(): void {

		$create = $this->createByApi(['pro' => FALSE, 'proPrice' => NULL, 'proPackaging' => NULL, 'privatePrice' => 4.5]);

		$this->assertEquals([201, 4.5], [$create['status'], $create['body']['privatePrice'] ?? NULL], json_encode($create['body']));

		$read = $this->callApi('GET', 'product/{id}', get: ['id' => $create['body']['id']])['body'];

		$response = $this->callApi('PUT', 'product/{id}', body: [
			'properties' => ['pro', 'proPrice', 'proPriceInitial', 'private', 'privatePrice', 'privatePriceInitial'],
			'pro' => $read['pro'],
			'proPrice' => $read['proPrice'],
			'proPriceInitial' => $read['proPriceInitial'],
			'private' => TRUE,
			'privatePrice' => 5.0,
			'privatePriceInitial' => NULL
		], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals(['pro' => FALSE, 'proPrice' => NULL, 'private' => TRUE, 'privatePrice' => 5.0], $this->readChannels($create['body']['id']));

	}

	/** Le formulaire de l'écran envoie le prix du canal que l'utilisateur vient de fermer : il n'est pas jugé. */
	public function testScreenIsNotJudged(): void {

		$eProduct = ProductLib::getById($this->createByApi([])['body']['id']);

		$fw = new \FailWatch();

		$eProduct->build(['pro', 'proPrice'], ['pro' => FALSE, 'proPrice' => 9.5], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals(NULL, $eProduct['proPrice']);

	}

}
?>

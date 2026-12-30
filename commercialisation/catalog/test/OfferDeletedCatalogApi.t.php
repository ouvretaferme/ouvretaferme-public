<?php
namespace catalog;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Un catalogue supprimé ne reçoit plus d'offre active par l'API, ni neuve ni réactivée.
 *
 * Supprimé, un catalogue reste cité par les dates de boutique qui le servaient, et la lecture des offres d'une date
 * ne regarde pas son état : une offre écrite dans lui se vendait sur la boutique ouverte, alors que le producteur
 * n'a plus d'écran pour la voir.
 *
 * Lancement : dev/test package=catalog file=OfferDeletedCatalogApi
 */
class OfferDeletedCatalogApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new OfferModel();
	}

	public function testDeletedCatalogTakesNoActiveOffer(): void {

		$catalog = $this->callApi('POST', 'catalog', body: [
			'name' => 'Test API catalogue supprimé '.uniqid(),
			'type' => 'private',
			'availability' => 'custom'
		])['body']['id'];

		$offer = $this->createOffer($catalog);

		$this->assertEquals(200, $this->callApi('PUT', 'catalogOffer/{id}', body: ['status' => 'inactive', 'properties' => ['status']], get: ['id' => $offer])['status'], 'contrôle : l\'offre se désactive');

		// Le catalogue garde son offre, il passe donc à l'état supprimé au lieu de disparaître
		CatalogLib::delete(CatalogLib::getById($catalog));

		$this->assertEquals(Catalog::DELETED, Catalog::model()->select('status')->whereId($catalog)->get()['status'], 'contrôle : le catalogue est supprimé');

		$create = $this->callApi('POST', 'catalogOffer', body: $this->getBody($catalog, $this->createProduct()));

		$this->assertEquals(400, $create['status'], 'une offre neuve dans un catalogue supprimé se refuse : '.json_encode($create['body']));
		$this->assertEquals(0, Offer::model()->whereCatalog($catalog)->whereId('!=', $offer)->count(), 'aucune offre neuve n\'est écrite');

		$update = $this->callApi('PUT', 'catalogOffer/{id}', body: ['status' => 'active', 'properties' => ['status']], get: ['id' => $offer]);

		$this->assertEquals(400, $update['status'], 'une offre d\'un catalogue supprimé ne se réactive pas : '.json_encode($update['body']));
		$this->assertEquals(Offer::INACTIVE, Offer::model()->select('status')->whereId($offer)->get()['status'], 'l\'offre reste inactive');

	}

	private function createProduct(): int {

		$eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'name' => 'Test API catalogue supprimé '.uniqid(),
			'profile' => \product\Product::OTHER,
			'distribution' => \product\Product::PRODUCTION,
			'pro' => FALSE,
			'private' => TRUE,
			'privatePrice' => 10.0,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'vat' => \product\ProductSetting::VAT_UNKNOWN,
			'discountable' => TRUE,
			'duplicateOf' => new \product\Product()
		]);

		// Sans build() : le produit n'est que le support de l'offre, ses valeurs sont celles que le test choisit
		\product\ProductLib::create($eProduct);

		return $eProduct['id'];

	}

	private function getBody(int $catalog, int $product): array {

		return [
			'catalog' => $catalog,
			'product' => $product,
			'price' => 10.0,
			'priceInitial' => NULL,
			'packaging' => NULL,
			'promotion' => 'none',
			'promotionCustom' => NULL,
			'limitMin' => NULL,
			'limitMax' => NULL,
			'limitStartAt' => NULL,
			'limitEndAt' => NULL
		];

	}

	private function createOffer(int $catalog): int {

		$create = $this->callApi('POST', 'catalogOffer', body: $this->getBody($catalog, $this->createProduct()));

		$this->assertEquals(201, $create['status'], 'contrôle : l\'offre est créée '.json_encode($create['body']));

		return $create['body']['id'];

	}

}
?>

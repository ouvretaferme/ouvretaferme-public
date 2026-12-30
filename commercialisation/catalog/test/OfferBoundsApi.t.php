<?php
namespace catalog;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Les bornes d'une offre se jugent l'une contre l'autre (`Offer::properties()`) : le maximum ne passe pas sous le
 * minimum, la fin de vente ne précède pas son début, une promotion libre porte son libellé. Le formulaire poste
 * toujours les deux, une modification partielle par l'API (`properties`) pouvait n'en nommer qu'une et écrivait alors
 * un maximum sous le minimum, une fin avant le début ou une promotion sans texte : elle les veut désormais ensemble.
 *
 * Et la fin de vente se juge sur la valeur postée : sur une offre enregistrée sans fin, l'étape lisait la fin en base,
 * nulle, et laissait passer une fin avant le début, à l'écran comme par l'API.
 *
 * Lancement : dev/test package=catalog file=OfferBoundsApi
 */
class OfferBoundsApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new OfferModel();
	}

	public function testBoundAloneIsRefused(): void {

		$id = $this->createOffer(['limitMin' => 5.0, 'limitStartAt' => '2027-03-01', 'promotion' => 'none']);

		foreach([
			['limitMax' => 2.0],
			['limitEndAt' => '2027-02-01'],
			['promotion' => 'custom'],
		] as $body) {

			$update = $this->callApi('PUT', 'catalogOffer/{id}', body: $this->getStandalone($body), get: ['id' => $id]);

			$this->assertEquals(400, $update['status'], json_encode($body).' seul est refusé');
			$this->assertEquals('property_together', $update['body'][0]['code'] ?? NULL, json_encode($body).' : '.json_encode($update['body']));

		}

		$read = $this->callApi('GET', 'catalogOffer/{id}', get: ['id' => $id]);

		$this->assertEquals(NULL, $read['body']['limitMax'], 'le maximum reste vide');
		$this->assertEquals(NULL, $read['body']['limitEndAt'], 'la fin reste vide');
		$this->assertEquals('none', $read['body']['promotion'], 'la promotion reste la même');

	}

	public function testBoundsTogetherAreJudged(): void {

		$id = $this->createOffer(['limitMin' => 5.0, 'limitStartAt' => '2027-03-01', 'promotion' => 'none']);

		$update = $this->callApi('PUT', 'catalogOffer/{id}', body: $this->getStandalone(['limitMin' => 5.0, 'limitMax' => 2.0]), get: ['id' => $id]);
		$this->assertEquals('Offer::limitMax.consistency', $update['body'][0]['code'] ?? NULL, 'un maximum sous le minimum : '.json_encode($update['body']));

		$update = $this->callApi('PUT', 'catalogOffer/{id}', body: $this->getStandalone(['promotion' => 'custom', 'promotionCustom' => NULL]), get: ['id' => $id]);
		$this->assertEquals(400, $update['status'], 'une promotion libre sans libellé : '.json_encode($update['body']));

		$update = $this->callApi('PUT', 'catalogOffer/{id}', body: $this->getStandalone(['limitMin' => 5.0, 'limitMax' => 8.0]), get: ['id' => $id]);
		$this->assertEquals(200, $update['status'], 'un maximum au-dessus du minimum : '.json_encode($update['body']));

	}

	/** L'offre est enregistrée sans fin : l'étape doit lire la fin postée, pas celle de la base. */
	public function testEndBeforeStartIsRefusedOnOfferWithoutEnd(): void {

		$id = $this->createOffer(['limitStartAt' => '2027-03-01']);

		$this->assertEquals(NULL, $this->callApi('GET', 'catalogOffer/{id}', get: ['id' => $id])['body']['limitEndAt'], 'contrôle : l\'offre n\'a pas de fin');

		$update = $this->callApi('PUT', 'catalogOffer/{id}', body: $this->getStandalone(['limitStartAt' => '2027-03-01', 'limitEndAt' => '2027-02-01']), get: ['id' => $id]);

		$this->assertEquals('Offer::limitEndAt.consistency', $update['body'][0]['code'] ?? NULL, 'une fin avant le début : '.json_encode($update['body']));
		$this->assertEquals(NULL, $this->callApi('GET', 'catalogOffer/{id}', get: ['id' => $id])['body']['limitEndAt'], 'la fin reste vide');

	}

	/** Une modification partielle : `properties` nomme ce que le corps porte. */
	private function getStandalone(array $body): array {
		return $body + ['properties' => array_keys($body)];
	}

	/** Une offre de particuliers au prix de son produit, créée par l'API, avec les bornes données. */
	private function createOffer(array $values): int {

		$catalog = $this->callApi('POST', 'catalog', body: [
			'name' => 'Test API bornes '.uniqid(),
			'type' => 'private',
			'availability' => 'custom'
		])['body']['id'];

		$eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'name' => 'Test API bornes '.uniqid(),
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

		$create = $this->callApi('POST', 'catalogOffer', body: $values + [
			'catalog' => $catalog,
			'product' => $eProduct['id'],
			'price' => 10.0,
			'priceInitial' => NULL,
			'packaging' => NULL,
			'promotion' => 'none',
			'promotionCustom' => NULL,
			'limitMin' => NULL,
			'limitMax' => NULL,
			'limitStartAt' => NULL,
			'limitEndAt' => NULL
		]);

		$this->assertEquals(201, $create['status'], 'contrôle : l\'offre est créée '.json_encode($create['body']));

		return $create['body']['id'];

	}

}
?>

<?php
namespace catalog;

/**
 * Le libellé d'une promotion n'existe qu'avec la promotion libre : envoyé avec une autre, il était effacé derrière un
 * 200 ou un 201, et il est maintenant refusé sous le nom de son champ.
 *
 * Lancement : dev/test package=catalog file=OfferReplacedApi
 */
class OfferReplacedApiTest extends CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new OfferModel();
	}

	private function createOfferByApi(array $values): array {

		$catalog = $this->callApi('POST', 'catalog', body: [
			'name' => 'Catalogue du décor '.uniqid(),
			'type' => 'private',
			'availability' => 'custom'
		])['body']['id'];

		return $this->callApi('POST', 'catalogOffer', body: $values + [
			'catalog' => $catalog,
			'product' => $this->getProduct()['id'],
			'price' => 10.0,
			'priceInitial' => NULL,
			'packaging' => NULL,
			'promotion' => Offer::NONE,
			'promotionCustom' => NULL,
			'limitMin' => NULL,
			'limitMax' => NULL,
			'limitStartAt' => NULL,
			'limitEndAt' => NULL
		]);

	}

	private function readPromotion(int $id): array {
		return Offer::model()->select(['promotion', 'promotionCustom'])->whereId($id)->get()->extracts(['promotion', 'promotionCustom']);
	}

	public function testCreateRefusesLabelWithoutCustomPromotion(): void {

		$response = $this->createOfferByApi(['promotion' => Offer::WEEK, 'promotionCustom' => 'Fin de saison']);

		$this->assertEquals([400, 'Offer::promotionCustom.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'promotionCustom']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');
		$this->assertEquals(0, Offer::model()->whereProduct($this->getProduct())->count(), 'aucune offre ne se crée');

		// Vide, comme l'envoie un client qui remplit tous les champs
		$response = $this->createOfferByApi(['promotionCustom' => '']);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$response = $this->createOfferByApi(['promotion' => Offer::CUSTOM, 'promotionCustom' => 'Fin de saison']);

		$this->assertEquals([201, 'Fin de saison'], [$response['status'], $response['body']['promotionCustom'] ?? NULL], json_encode($response['body']));

	}

	public function testUpdateRefusesLabelWithoutCustomPromotion(): void {

		$id = $this->createOfferByApi(['promotion' => Offer::CUSTOM, 'promotionCustom' => 'Fin de saison'])['body']['id'];
		$put = fn(string $promotion, ?string $promotionCustom): array => $this->callApi('PUT', 'catalogOffer/{id}', body: ['properties' => ['promotion', 'promotionCustom'], 'promotion' => $promotion, 'promotionCustom' => $promotionCustom], get: ['id' => $id]);

		$response = $put(Offer::NONE, 'Dernières bottes');

		$this->assertEquals([400, 'Offer::promotionCustom.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertEquals(['promotion' => Offer::CUSTOM, 'promotionCustom' => 'Fin de saison'], $this->readPromotion($id), 'rien ne s\'écrit');

		// L'offre relue change de promotion : son libellé enregistré s'efface sans refus
		$response = $put(Offer::NONE, 'Fin de saison');

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals(['promotion' => Offer::NONE, 'promotionCustom' => NULL], $this->readPromotion($id));

	}

}
?>

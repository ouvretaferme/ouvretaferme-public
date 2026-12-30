<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * L'ouverture des commandes précède leur fermeture, et la livraison ne vient pas avant la fermeture. Le formulaire
 * poste les trois ensemble, une modification partielle par l'API (`properties`) n'en nomme qu'une : l'ouverture se
 * juge alors contre la fermeture en base, comme la livraison, au lieu de passer sans être comparée.
 *
 * Lancement : dev/test package=shop file=DateBoundsApi
 */
class DateBoundsApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	public function testOrderStartAloneIsJudged(): void {

		$eDate = $this->createDate();

		$response = $this->update($eDate, ['orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('+8 days'))]);

		$this->assertEquals('Date::orderStartAt.consistency', $response['body'][0]['code'] ?? NULL, 'une ouverture après la fermeture : '.json_encode($response['body']));
		$this->assertEquals($eDate['orderStartAt'], DateLib::getById($eDate['id'])['orderStartAt'], 'l\'ouverture reste la même');

		$response = $this->update($eDate, ['orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('+2 days'))]);

		$this->assertEquals(200, $response['status'], 'une ouverture avant la fermeture : '.json_encode($response['body']));

	}

	public function testDeliveryAloneIsJudged(): void {

		$eDate = $this->createDate();

		$response = $this->update($eDate, ['deliveryDate' => date('Y-m-d', \Clock::shift('+5 days'))]);

		$this->assertEquals('Date::deliveryDate.consistency', $response['body'][0]['code'] ?? NULL, 'une livraison avant la fermeture : '.json_encode($response['body']));
		$this->assertEquals($eDate['deliveryDate'], DateLib::getById($eDate['id'])['deliveryDate'], 'la livraison reste la même');

		$response = $this->update($eDate, ['deliveryDate' => date('Y-m-d', \Clock::shift('+12 days'))]);

		$this->assertEquals(200, $response['status'], 'une livraison après la fermeture : '.json_encode($response['body']));

	}

	private function update(Date $eDate, array $body): array {
		return $this->callApi('PUT', 'shopDate/{id}', $body + ['properties' => array_keys($body)], get: ['id' => $eDate['id']]);
	}

	/** Une date d'une boutique personnelle : commandes du lendemain à J+7, livraison à J+10. */
	private function createDate(): Date {

		// Créée hors requête, avant que le premier appel n'ait posé l'utilisateur en ligne : createdBy resterait nul
		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$eShop = new Shop([
			'name' => 'Boutique API '.uniqid(),
			'fqn' => 'test-api-date-bounds-'.uniqid(),
			'structure' => $this->eStructure,
			'type' => Shop::PRIVATE,
			'shared' => FALSE,
			'hasPoint' => FALSE,
			'customDisplay' => Shop::LINE,
			'productInput' => Shop::PLUS_MINUS
		]);

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog'
		]);

		return $this->inStructure($this->eStructure, function() use($eShop, $eDate) {

			ShopLib::create($eShop);

			// Sans build() : le test pose des bornes dans l'ordre, et éprouve leur modification, pas leur saisie
			DateLib::create($eDate);

			return DateLib::getById($eDate['id']);

		});

	}

}
?>

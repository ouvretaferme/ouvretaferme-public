<?php
namespace shop;

/**
 * Une valeur que la boutique ou sa date de vente ne garde pas est refusée par l'API sous le nom de son champ, au lieu
 * d'être écartée derrière un 200 ou un 201 : un mode de livraison qui n'est pas celui de la structure, la consigne
 * d'un commentaire que la boutique ne demande pas.
 *
 * Lancement : dev/test package=shop file=ShopReplacedApi
 */
class ShopReplacedApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	private function createPoint(\structure\Structure $eStructure, string $status = Point::ACTIVE): Point {

		$ePoint = new Point([
			'structure' => $eStructure,
			'name' => 'Point du décor '.uniqid(),
			'type' => Point::PLACE,
			'status' => $status,
		]);

		// Sans build() : il jugerait l'adresse et les créneaux que saisit le gérant ; le test ne se sert que du point
		$this->inStructure($eStructure, fn() => PointLib::create($ePoint));

		return $ePoint;

	}

	private function createDate(array $points): array {

		return $this->callApi('POST', 'shopDate', body: [
			'shop' => $this->getShop()['id'],
			'source' => 'date-catalog',
			'catalogs' => [$this->getCatalog()['id']],
			'orderStartAt' => date('Y-m-d H:i:00', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:00', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => $points,
		]);

	}

	private function getCatalog(): \catalog\Catalog {

		return $this->once('catalog', function() {

			$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);
			$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue du décor '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));

			\catalog\CatalogLib::create($eCatalog);

			// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
			new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

			return $eCatalog;

		});

	}

	private function readPoints(int $date): array {

		$points = Date::model()->whereId($date)->getValue('points');
		sort($points);

		return $points;

	}

	/** Le mode de livraison d'une autre structure, ou retiré, manquait à la date que le client croyait complète. */
	public function testDateRefusesPointItCannotOffer(): void {

		$points = [$this->createPoint($this->eStructure)['id'], $this->createPoint($this->eStructure)['id']];

		$unknown = [
			'une autre structure' => $this->createPoint(\structure\StructureLib::getById(\structure\FixtureLib::F2))['id'],
			'retiré' => $this->createPoint($this->eStructure, Point::DELETED)['id'],
		];

		$create = $this->createDate($points);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$id = $create['body']['id'];

		$before = Date::model()->whereShop($this->getShop())->count();

		foreach($unknown as $case => $point) {

			$response = $this->createDate([$points[0], $point]);

			$this->assertEquals([400, 'Date::points.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $case.' à la création : '.json_encode($response['body']));
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'points']), $response['body'][0]['message'] ?? NULL, 'le message commun conseille null, que la date refuse');

			$response = $this->callApi('PUT', 'shopDate/{id}', body: ['properties' => ['points'], 'points' => [...$points, $point]], get: ['id' => $id]);

			$this->assertEquals([400, 'Date::points.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $case.' à la modification : '.json_encode($response['body']));

		}

		$this->assertEquals($before, Date::model()->whereShop($this->getShop())->count(), 'aucune date ne se crée');
		$this->assertEquals($points, $this->readPoints($id), 'la date garde ses modes de livraison');

	}

	/** L'ordre des modes de livraison ne se garde pas : une liste réordonnée est la même. */
	public function testDateAcceptsPointsInAnyOrder(): void {

		$points = [$this->createPoint($this->eStructure)['id'], $this->createPoint($this->eStructure)['id']];

		foreach([$points, array_reverse($points)] as $value) {

			$create = $this->createDate($value);

			$this->assertEquals(201, $create['status'], json_encode($create['body']));
			$this->assertEquals($points, $this->readPoints($create['body']['id']));

			$response = $this->callApi('PUT', 'shopDate/{id}', body: ['properties' => ['points'], 'points' => array_reverse($value)], get: ['id' => $create['body']['id']]);

			$this->assertEquals(200, $response['status'], json_encode($response['body']));

		}

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['properties' => ['points'], 'points' => [$points[1]]], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([$points[1]], $this->readPoints($create['body']['id']), 'un mode de livraison se retire');

		// Une liste filtrée par le client garde ses numéros, et part en objet
		$gap = $this->createDate([0 => $points[0], 2 => $points[1]]);

		$this->assertEquals(201, $gap['status'], json_encode($gap['body']));
		$this->assertEquals($points, $this->readPoints($gap['body']['id']));

	}

	/** Un mode de livraison retiré depuis reste dans la date relue, qui se réécrit sans lui. */
	public function testDateAcceptsItsOwnPoints(): void {

		$points = [$this->createPoint($this->eStructure)['id'], $this->createPoint($this->eStructure)['id']];

		$id = $this->createDate($points)['body']['id'];

		Point::model()->whereId($points[1])->update(['status' => Point::DELETED]);

		$read = $this->callApi('GET', 'shopDate/{id}', get: ['id' => $id])['body']['points'];

		$this->assertEquals(2, count($read), 'témoin : la date relue porte encore le point retiré');

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['properties' => ['points'], 'points' => $read], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([$points[0]], $this->readPoints($id));

	}

	/** L'écran coche les modes de livraison que la page proposait à son ouverture : il n'est pas jugé. */
	public function testDatePointsOfTheScreenAreNotJudged(): void {

		$points = [$this->createPoint($this->eStructure)['id'], $this->createPoint($this->eStructure, Point::DELETED)['id']];

		$eDate = new Date(['structure' => $this->eStructure, 'shop' => $this->getShop()]);

		$fw = new \FailWatch();

		$eDate->build(['points'], ['points' => $points], new \PropertyList('create'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals([$points[0]], $eDate['points']);

	}

	/** La consigne envoyée avec un commentaire fermé était effacée derrière un 200. */
	public function testShopRefusesCaptionOfClosedComment(): void {

		$id = $this->getShop()['id'];
		$put = fn(array $body): array => $this->callApi('PUT', 'shop/{id}', body: $body + ['properties' => array_keys($body)], get: ['id' => $id]);
		$read = fn(): array => Shop::model()->select(['comment', 'commentCaption'])->whereId($id)->get()->extracts(['comment', 'commentCaption']);

		$response = $put(['comment' => TRUE, 'commentCaption' => 'Précisez le créneau']);

		$this->assertEquals([200, 'Précisez le créneau'], [$response['status'], $response['body']['commentCaption'] ?? NULL], json_encode($response['body']));

		$response = $put(['comment' => FALSE, 'commentCaption' => 'Précisez le jour']);

		$this->assertEquals([400, 'Shop::commentCaption.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));
		$this->assertEquals(['comment' => TRUE, 'commentCaption' => 'Précisez le créneau'], $read(), 'rien ne s\'écrit');

		// La boutique relue se réécrit, commentaire fermé : la consigne enregistrée s'efface avec lui
		$response = $put(['comment' => FALSE, 'commentCaption' => 'Précisez le créneau']);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals(['comment' => FALSE, 'commentCaption' => NULL], $read());

		// Le formulaire de l'écran envoie toujours la consigne, même cachée
		$fw = new \FailWatch();

		$eShop = ShopLib::getById($id);
		$eShop->build(['comment', 'commentCaption'], ['comment' => FALSE, 'commentCaption' => 'Précisez le jour'], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals(NULL, $eShop['commentCaption']);

	}

}
?>

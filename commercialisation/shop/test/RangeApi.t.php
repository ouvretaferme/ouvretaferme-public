<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * Test bout-en-bout de l'API publique shop\Range (commercialisation/shop/api/Range_0_1beta.a.php),
 * le rattachement d'un catalogue à une boutique collective.
 *
 * C'est le geste du producteur qui participe : il pose ses produits sur l'étal commun. La structure
 * de référence en pose un, sur une boutique de la seconde structure du décor qu'elle rejoint, et
 * celle-ci, qui l'anime, le lit aussi. Le droit de chaque rôle sous une application officielle est joué
 * par `ShopRoleGuardApiTest`, sur les trois routes d'écriture de `shopRange`.
 *
 * Lancement : dev/test package=shop file=RangeApi
 */
class RangeApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;
	use ShareFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new RangeModel();
	}

	/**
	 * Boutiques, participation, catalogue et rattachement vivent dans la base commune : tout se pose
	 * dans la transaction du test, la boutique collective chez la seconde structure du décor.
	 */
	private function createShop(\structure\Structure $eStructure, bool $shared): Shop {

		// `createdBy` se date de l'utilisateur en ligne, que la colonne exige
		\user\ConnectionLib::setOnline($this->getAdmin());

		$eShop = new Shop([
			'name' => 'Boutique API '.uniqid(),
			'fqn' => 'test-api-range-'.uniqid(),
			'structure' => $eStructure,
			'type' => Shop::PRIVATE,
			'shared' => $shared,
			'hasPoint' => FALSE
		]);

		// La boutique est une ligne de sa structure, qui l'écrit et la relit
		return $this->inStructure($eStructure, function() use($eShop) {

			// Sans build() : il jugerait l'adresse (fqn), le paiement et le partage que règle le gérant ; le test fixe des valeurs uniques et valides, et éprouve ce qu'on fait de la boutique, pas sa saisie
			ShopLib::create($eShop);

			return Shop::model()
				->select(Shop::getSelection())
				->whereId($eShop['id'])
				->get();

		});

	}

	private function getJoinedShop(): Shop {

		$eShop = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE);

		$this->joinAsProducer($eShop, $this->eStructure);

		return $eShop;

	}

	private function createCatalog(\structure\Structure $eStructure): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $eStructure]);
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue étal '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		\catalog\CatalogLib::create($eCatalog);
		// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	private function getOwnRange(): Range {

		$eRange = new Range([
			'shop' => $this->getJoinedShop(),
			'structure' => $this->eStructure,
			'catalog' => $this->createCatalog($this->eStructure),
			'status' => Range::MANUAL,
			'cDate' => new \Collection()
		]);

		// Sans build() : il jugerait le catalogue et les dates à rattacher que poste le formulaire ; le test pose une gamme sans date, que l'API doit lire telle quelle
		RangeLib::create($eRange);

		// La boutique est une ligne de l'autre structure : la gamme la porte par son seul identifiant
		return $this->loadRange($eRange['id']);

	}

	private function loadRange(int $id): Range {

		return Range::model()
			->select(Range::model()->getProperties())
			->whereId($id)
			->get();

	}

	/** Une vente à venir de la boutique, sans catalogue. */
	private function createDate(Shop $eShop): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $eShop['structure'],
			'status' => Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog'
		]);

		// La date est une ligne de la structure qui tient la boutique. Sans build() : il jugerait l'ordre des bornes de
		// commande et la livraison que saisit le gérant, que le test pose dans l'ordre
		$this->inStructure($eShop['structure'], fn() => DateLib::create($eDate));

		return $eDate;

	}

	/** Un appel sous le jeton d'une autre structure que celle de référence. */
	private function callApiAs(int $structureId, string $method, string $route, array $body = [], array $get = []): array {

		$tokenInitial = \api\ApiSetting::$devAccessToken;

		try {

			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($structureId);

			return $this->callApi($method, $route, $body, $get);

		} finally {
			\api\ApiSetting::$devAccessToken = $tokenInitial;
		}

	}

	public function testRead(): void {

		$eRange = $this->getOwnRange();
		$this->assertTrue($eRange->notEmpty(), 'le rattachement du décor n\'a pas été écrit');

		$response = $this->callApi('GET', 'shopRange/{id}', get: ['id' => $eRange['id']]);

		$expected = [
			'id' => $eRange['id'],
			'shop' => $eRange['shop']['id'],
			'structure' => $this->eStructure['id'],
			'catalog' => $eRange['catalog']['id'],
			'department' => NULL,
			'status' => 'manual'
		];

		$this->assertEquals([200, $expected], [$response['status'], $response['body']], 'le producteur lit son rattachement');

		$response = $this->callApiAs(\structure\FixtureLib::F2, 'GET', 'shopRange/{id}', get: ['id' => $eRange['id']]);

		$this->assertEquals([200, $expected], [$response['status'], $response['body']], 'l\'animateur de la boutique lit celui de son participant');

	}

	/** Le rattachement d'un autre producteur à une boutique que la structure n'anime pas ne se lit pas, ne se modifie pas, ne se retire pas. */
	public function testForeignRangeIsNotFound(): void {

		$eStructureOwner = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eStructureProducer = \structure\StructureLib::getById(\structure\FixtureLib::F3);

		$present = ($eStructureOwner->notEmpty() and $eStructureProducer->notEmpty());

		if($this->assertDecorPresent($present, 'la deuxième et la troisième structures du décor') === FALSE) {
			return;
		}

		$eShop = $this->createShop($eStructureOwner, TRUE);

		$this->joinAsProducer($eShop, $eStructureProducer);

		$eRange = new Range([
			'shop' => $eShop,
			'structure' => $eStructureProducer,
			'catalog' => $this->createCatalog($eStructureProducer),
			'status' => Range::MANUAL,
			'cDate' => new \Collection()
		]);

		// Sans build() : il jugerait le catalogue et les dates que poste le formulaire ; seule compte la structure qui le porte
		RangeLib::create($eRange);

		$response = $this->callApiAs($eStructureOwner['id'], 'GET', 'shopRange/{id}', get: ['id' => $eRange['id']]);

		$this->assertEquals(200, $response['status'], 'témoin : l\'animatrice de la boutique le lit');

		foreach([
			'GET' => [],
			'PUT' => ['properties' => ['status'], 'status' => Range::AUTO],
			'DELETE' => []
		] as $method => $body) {

			$response = $this->callApi($method, 'shopRange/{id}', $body, ['id' => $eRange['id']]);

			$this->assertEquals([404, 'not_found'], [$response['status'], $response['body'][0]['code'] ?? NULL], $method.' ne trouve pas le rattachement d\'une boutique étrangère');

		}

		$this->assertEquals(Range::MANUAL, $this->loadRange($eRange['id'])['status'] ?? NULL, 'le rattachement n\'a pas bougé');

	}

	/** Le rattachement est écrit chez la structure, et le catalogue se pose sur la date désignée, sur elle seule. */
	public function testCreate(): void {

		$eShop = $this->getJoinedShop();
		$eCatalog = $this->createCatalog($this->eStructure);

		$eDate = $this->createDate($eShop);
		$eDateOther = $this->createDate($eShop);

		$response = $this->callApi('POST', 'shopRange', [
			'shop' => $eShop['id'],
			'catalog' => $eCatalog['id'],
			'status' => Range::MANUAL,
			'datesList' => [$eDate['id']]
		]);

		$this->assertEquals(201, $response['status']);
		$this->assertEquals($eCatalog['id'], $response['body']['catalog']);
		$this->assertEquals($eShop['id'], $response['body']['shop']);

		$eRange = $this->loadRange($response['body']['id']);

		$this->assertEquals([$eShop['id'], $this->eStructure['id'], $eCatalog['id'], Range::MANUAL], [$eRange['shop']['id'], $eRange['structure']['id'], $eRange['catalog']['id'], $eRange['status']], 'le rattachement est écrit chez la structure du jeton');
		$this->assertEquals([$eCatalog['id']], $this->readCatalogs($eDate), 'la date désignée porte le catalogue');
		$this->assertEquals([], $this->readCatalogs($eDateOther), 'la date qui n\'est pas désignée ne le porte pas');

	}

	/** Une vente se nomme par son identifiant, en nombre ou en texte. Sinon, rien n'est rattaché. */
	public function testCreateDatesAreNamedByTheirId(): void {

		$eShop = $this->getJoinedShop();
		$eCatalog = $this->createCatalog($this->eStructure);
		$eDate = $this->createDate($eShop);

		$input = ['shop' => $eShop['id'], 'catalog' => $eCatalog['id'], 'status' => Range::MANUAL];

		foreach([
			'[true]' => [TRUE],
			'true' => TRUE,
			'une vente nommée et true' => [$eDate['id'], TRUE],
			'un nombre à virgule, que PHP tronque en l\'identifiant de la vente' => [$eDate['id'] + 0.5],
			'un texte' => ['abc'],
			'une liste de listes' => [[$eDate['id']]]
		] as $label => $value) {

			$response = $this->callApi('POST', 'shopRange', $input + ['datesList' => $value]);

			$this->assertEquals([400, ['Range::datesList.ids']], [$response['status'], array_column($response['body'], 'code')], $label);

		}

		$this->assertEquals([0, []], [Range::model()->whereShop($eShop)->count(), $this->readCatalogs($eDate)], 'aucun rattachement n\'est écrit par un envoi refusé');

		$response = $this->callApi('POST', 'shopRange', $input + ['datesList' => [(string)$eDate['id']]]);

		$this->assertEquals([201, [$eCatalog['id']]], [$response['status'], $this->readCatalogs($eDate)], 'un identifiant en texte pose le catalogue sur la vente');

	}

	/** Une structure ne pose sur l'étal que son propre catalogue. */
	public function testCreateRejectsForeignCatalog(): void {

		$eShop = $this->getJoinedShop();
		$eCatalogForeign = $this->createCatalog($eShop['structure']);

		$response = $this->callApi('POST', 'shopRange', [
			'shop' => $eShop['id'],
			'catalog' => $eCatalogForeign['id'],
			'status' => Range::MANUAL,
			'datesList' => []
		]);

		$this->assertEquals([400, ['Range::catalog.check']], [$response['status'], array_column($response['body'], 'code')], 'le catalogue d\'une autre structure est refusé');
		$this->assertEquals(0, Range::model()->whereShop($eShop)->count(), 'aucun rattachement n\'est écrit');

	}

	/** On ne pose ses produits que sur un étal que l'on a rejoint. */
	public function testCreateOnNonJoinedShop(): void {

		$eShopForeign = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE);

		$this->assertFalse(in_array($eShopForeign['id'], ShopLib::getVisibleIdsByStructure($this->eStructure)), 'la boutique collective non rejointe n\'est pas visible de la structure de référence');

		$this->assertShopRefused($eShopForeign);

	}

	/** Une boutique personnelle n'a pas d'étal partagé : le rattachement n'y a pas de sens. */
	public function testCreateOnPersonalShop(): void {

		$eShopPersonal = $this->createShop($this->eStructure, FALSE);

		$this->assertFalse($eShopPersonal['shared'], 'la boutique de la structure de référence est personnelle');

		$this->assertShopRefused($eShopPersonal);

	}

	/** La boutique est inconnue de la route, avec un catalogue que la structure pourrait rattacher ailleurs. */
	private function assertShopRefused(Shop $eShop): void {

		$response = $this->callApi('POST', 'shopRange', [
			'shop' => $eShop['id'],
			'catalog' => $this->createCatalog($this->eStructure)['id'],
			'status' => Range::MANUAL,
			'datesList' => []
		]);

		$this->assertEquals([404, 'unknown_shop'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'la boutique est inconnue');
		$this->assertEquals(0, Range::model()->whereShop($eShop)->count(), 'aucun rattachement n\'est écrit');

	}

	public function testUpdateStatus(): void {

		$eRange = $this->getOwnRange();

		$response = $this->callApi('PUT', 'shopRange/{id}', [
			'properties' => ['status'],
			'status' => Range::AUTO
		], get: ['id' => $eRange['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals(Range::AUTO, $response['body']['status']);
		$this->assertEquals(Range::AUTO, $this->loadRange($eRange['id'])['status'], 'le rattachement suit désormais les ventes à venir');

	}

	/** Le rattachement disparait, et lui seul. */
	public function testDelete(): void {

		$eRange = $this->getOwnRange();
		$eRangeOther = $this->getOwnRange();

		$response = $this->callApi('DELETE', 'shopRange/{id}', get: ['id' => $eRange['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue($this->loadRange($eRange['id'])->empty(), 'le rattachement n\'est plus en base');
		$this->assertTrue($this->loadRange($eRangeOther['id'])->notEmpty(), 'l\'autre rattachement de la structure reste');

		$read = $this->callApi('GET', 'shopRange/{id}', get: ['id' => $eRange['id']]);

		$this->assertEquals(404, $read['status']);

	}

	/** Les catalogues que la date porte en base. */
	private function readCatalogs(Date $eDate): array {
		return Date::model()->whereId($eDate['id'])->getValue('catalogs');
	}

}
?>

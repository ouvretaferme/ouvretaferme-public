<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Test bout-en-bout de l'API publique shop\Point (commercialisation/shop/api/Point_0_1beta.a.php),
 * les points de retrait, via \ApiRoute::run() (cf \dev\ApiTest).
 *
 * Lancement : dev/test package=shop file=PointApi
 */
class PointApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new PointModel();
	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();

		parent::tearDown();

		// Le choix de prestataire lu par le test reste dans la mémoire du processus, que la transaction n'annule pas
		\payment\ConfigurationLib::forgetAll();

	}

	/** Les points vivent dans la base commune : ils se posent dans la transaction du test. */
	private function createPoint(\structure\Structure $eStructure, string $type = Point::PLACE): Point {

		$ePoint = new Point([
			'structure' => $eStructure,
			'name' => 'Point API '.uniqid(),
			'type' => $type,
			'mode' => match($type) {
				Point::PLACE => NULL,
				Point::HOME => Point::TOUR
			},
			'status' => Point::ACTIVE,
		]);

		// Le point est une ligne de sa structure, qui l'écrit et le relit
		return $this->inStructure($eStructure, function() use($ePoint) {

			// Sans build() : il jugerait le nom, le lieu, l'adresse et les créneaux que saisit le gérant ; le test pose un mode complet et éprouve son usage, pas sa saisie
			PointLib::create($ePoint);

			return Point::model()
				->select(Point::getSelection())
				->whereId($ePoint['id'])
				->get();

		});

	}

	private function getPoint(): Point {
		return $this->createPoint($this->eStructure);
	}

	/**
	 * La règle que l'écran et l'API partagent désormais (PointLib::acceptTypeAndMode()). Les couples
	 * refusés comptent autant que les couples acceptés : la garde de point.p.php instanciait son
	 * exception sans la lever, et ne refusait donc rien.
	 */
	public function testAcceptTypeAndMode(): void {

		$this->assertTrue(PointLib::acceptTypeAndMode(Point::PLACE, NULL));
		$this->assertTrue(PointLib::acceptTypeAndMode(Point::HOME, Point::TOUR));
		$this->assertTrue(PointLib::acceptTypeAndMode(Point::HOME, Point::SHIPPING));

		$this->assertFalse(PointLib::acceptTypeAndMode(Point::PLACE, Point::TOUR));
		$this->assertFalse(PointLib::acceptTypeAndMode(Point::PLACE, Point::SHIPPING));
		$this->assertFalse(PointLib::acceptTypeAndMode(Point::HOME, NULL));
		$this->assertFalse(PointLib::acceptTypeAndMode(NULL, NULL));
		$this->assertFalse(PointLib::acceptTypeAndMode('garage', NULL));

	}

	public function testList(): void {

		$this->getPoint();

		$response = $this->callApi('GET', 'pointList');

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(array_key_exists('count', $response['body']));
		$this->assertTrue($response['body']['count'] > 0);

	}

	/** Les moyens de paiement et le lieu sortent, la structure propriétaire non : elle est celle du jeton. */
	public function testListFields(): void {

		$this->getPoint();

		$response = $this->callApi('GET', 'pointList', get: ['limit' => 1]);

		$ePoint = $response['body']['list'][0];

		foreach(['id', 'name', 'type', 'status', 'paymentOffline'] as $field) {
			$this->assertTrue(array_key_exists($field, $ePoint), $field.' manquant');
		}

		$this->assertFalse(array_key_exists('structure', $ePoint));
		$this->assertFalse(array_key_exists('createdAt', $ePoint));

	}

	public function testListFilterType(): void {

		$ePoint = $this->createPoint($this->eStructure, Point::PLACE);
		$this->createPoint($this->eStructure, Point::HOME);

		$response = $this->callApi('GET', 'pointList', get: ['type' => Point::PLACE]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([$ePoint['id']], array_column($response['body']['list'], 'id'), 'le filtre garde un point à domicile, ou écarte le point sur place');

		foreach($response['body']['list'] as $ePoint) {
			$this->assertEquals(Point::PLACE, $ePoint['type']);
		}

	}

	public function testRead(): void {

		$ePoint = $this->getPoint();

		$response = $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($ePoint['id'], $response['body']['id']);

	}

	/** Un point qui n'est pas à la structure du jeton n'existe pas pour elle. */
	public function testReadOtherStructure(): void {

		$ePointOther = $this->createPoint(\structure\StructureLib::getById(\structure\FixtureLib::F2));

		$this->assertTrue($ePointOther->notEmpty(), 'le point de la seconde structure n\'a pas été écrit');

		$response = $this->callApi('GET', 'point/{id}', get: ['id' => $ePointOther['id']]);

		$this->assertEquals(404, $response['status']);

	}

	public function testCreatePlace(): void {

		$response = $this->callApi('POST', 'point', [
			'type' => Point::PLACE,
			'name' => 'Point de test API',
			'description' => 'Créé par PointApiTest',
			'place' => 'Place du marché',
			'address' => '1 rue du Test, 63450 Tallende'
		]);

		$this->assertEquals(201, $response['status']);
		$this->assertEquals(Point::PLACE, $response['body']['type']);
		$this->assertEquals('Point de test API', $response['body']['name']);
		$this->assertEquals(Point::ACTIVE, $response['body']['status']);

	}

	public function testCreateHomeTour(): void {

		$response = $this->callApi('POST', 'point', [
			'type' => Point::HOME,
			'mode' => Point::TOUR,
			'name' => 'Tournée de test API',
			'zone' => 'Vallée de la Monne'
		]);

		$this->assertEquals(201, $response['status']);
		$this->assertEquals(Point::TOUR, $response['body']['mode']);

	}

	/** Une livraison à domicile sans mode ne dit pas si elle est expédiée ou tournée. */
	public function testCreateHomeWithoutMode(): void {

		$response = $this->callApi('POST', 'point', [
			'type' => Point::HOME,
			'name' => 'Sans mode'
		]);

		// la cohérence du couple est portée par Point::acceptCreate(), que le socle relaie
		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_create', $response['body'][0]['code']);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST point']['precondition']['accept_create'], $response['body'][0]['message'] ?? NULL);

	}

	public function testCreatePlaceWithMode(): void {

		$response = $this->callApi('POST', 'point', [
			'type' => Point::PLACE,
			'mode' => Point::TOUR,
			'name' => 'Sur place avec mode',
			'description' => 'Refusé avant toute construction',
			'place' => 'Ici',
			'address' => 'Là'
		]);

		// la cohérence du couple est portée par Point::acceptCreate(), que le socle relaie
		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_create', $response['body'][0]['code']);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST point']['precondition']['accept_create'], $response['body'][0]['message'] ?? NULL);

	}

	public function testCreateUnknownType(): void {

		foreach(['garage', '', 1, TRUE, [Point::PLACE], NULL] as $type) {

			$response = $this->callApi('POST', 'point', [
				'type' => $type,
				'name' => 'Type inventé'
			]);

			$this->assertEquals([400, ['invalid_type']], [$response['status'], array_column($response['body'], 'code')], 'type à '.json_encode($type));

		}

	}

	/** Un mode en tableau répondait 500, un mode inventé un 412 qui ne nommait aucun champ (relevé le 2026-12-25). */
	public function testCreateUnknownMode(): void {

		$create = fn(string $type, mixed $mode, string $name, array $body = []): array => $this->callApi('POST', 'point', $body + [
			'type' => $type,
			'mode' => $mode,
			'name' => $name,
			'zone' => 'Vallée de la Monne',
			'description' => 'Créé par PointApiTest',
			'place' => 'Place du marché',
			'address' => '1 rue du Test, 63450 Tallende'
		]);

		$name = 'Mode inventé '.uniqid();
		$count = fn(): int => Point::model()->whereStructure($this->eStructure)->whereName($name)->count();

		foreach([Point::HOME, Point::PLACE] as $type) {

			foreach(['velo', '', 1, TRUE, [Point::TOUR], ['mode' => Point::TOUR]] as $mode) {

				$response = $create($type, $mode, $name);
				$case = $type.', mode à '.json_encode($mode);

				$this->assertEquals([400, ['Point::mode.check']], [$response['status'], array_column($response['body'], 'code')], $case.' : '.json_encode($response['body']));
				$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', 'mode'), $case.' : le message nomme le champ');

			}

		}

		$this->assertEquals(0, $count(), 'aucun refus n\'écrit');

		$this->assertEquals(201, $create(Point::HOME, Point::SHIPPING, $name, ['zone' => NULL, 'place' => NULL, 'address' => NULL])['status'], 'le même envoi avec un mode connu est accepté');
		$this->assertEquals(1, $count(), 'et le point est écrit');

	}

	/** Une expédition n'a ni zone ni lieu : ils se refusent remplis, un par un, et passent à null. */
	public function testCreateShippingRefusesThePlace(): void {

		$empty = ['zone' => NULL, 'place' => NULL, 'address' => NULL];
		$body = $empty + ['type' => Point::HOME, 'mode' => Point::SHIPPING, 'name' => 'Expédition '.uniqid(), 'description' => 'Créée par PointApiTest'];
		$count = fn(): int => Point::model()->whereStructure($this->eStructure)->whereName($body['name'])->count();

		foreach(['zone' => 'Vallée de la Monne', 'place' => 'Place du marché', 'address' => '1 rue du Test, 63450 Tallende'] as $property => $value) {

			$response = $this->callApi('POST', 'point', [$property => $value] + $body);

			$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $property.' : '.json_encode($response['body']));
			$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', $property), $property.' : le message nomme le champ');

		}

		$this->assertEquals(0, $count(), 'aucun refus n\'écrit de point');

		$response = $this->callApi('POST', 'point', $body);

		$this->assertEquals([201, 1], [$response['status'], $count()], json_encode($response['body']));

	}

	/** La création lit `type` et `mode`, que la modification n'écrit pas : une autre valeur s'y refuse, et celle relue passe. */
	public function testUpdateKeepsTypeAndMode(): void {

		$ePoint = $this->getPoint();
		$body = $this->getUpdateBody();

		foreach(['type' => Point::HOME, 'mode' => Point::TOUR] as $property => $value) {

			$response = $this->callApi('PUT', 'point/{id}', $body + [$property => $value], get: ['id' => $ePoint['id']]);

			$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $property.' : '.json_encode($response['body']));

		}

		$response = $this->callApi('PUT', 'point/{id}', $body + ['type' => Point::PLACE, 'mode' => NULL], get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, $body['name'], Point::PLACE], [$response['status'], $response['body']['name'] ?? NULL, $response['body']['type'] ?? NULL], json_encode($response['body']));

	}

	/** Les champs lus hors de la liste de création se publient à la création seule. */
	public function testReferencePublishesTheFieldsReadOnCreate(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$schemas = \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule)['components']['schemas'];

		foreach([['Point', 'type'], ['Point', 'mode'], ['ShopDate', 'shop'], ['ShopDate', 'continuous']] as [$schema, $property]) {
			$this->assertTrue(isset($schemas[$schema.'Write']['properties'][$property]), $schema.'.'.$property.' se publie à la création');
			$this->assertFalse(isset($schemas[$schema.'Update']['properties'][$property]), $schema.'.'.$property.' ne se publie pas à la modification');
		}

	}

	public function testUpdate(): void {

		$ePoint = $this->getPoint();

		$this->assertTrue($ePoint->notEmpty(), 'le point du décor n\'a pas été écrit');

		$response = $this->callApi('PUT', 'point/{id}', [
			'properties' => ['name'],
			'name' => 'Nom modifié par API'
		], get: ['id' => $ePoint['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('Nom modifié par API', $response['body']['name']);

	}

	/** La carte se publie au PUT seul : la création ne l'écrit jamais. */
	public function testReferencePublishesTheCardOnUpdate(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$spec = \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule);

		$update = $spec['components']['schemas']['PointUpdate']['properties'];

		$this->assertEquals(['boolean', TRUE], [$update['paymentCard']['type'] ?? NULL, $update['paymentCard']['nullable'] ?? NULL], 'PUT point/{id} publie paymentCard, qui peut être nul');
		$this->assertTrue(array_key_exists('paymentTransfer', $update), 'le PUT garde ses autres moyens de paiement');
		$this->assertFalse(array_key_exists('additionalProperties', $spec['components']['schemas']['PointUpdate']), 'PUT point/{id} nomme tous les champs qu\'il lit');
		$this->assertFalse(array_key_exists('paymentCard', $spec['components']['schemas']['PointWrite']['properties']), 'POST point ne publie pas paymentCard');

	}

	/** Reliée à un prestataire de carte, la structure envoie la carte avec le reste du corps, et la relit. */
	public function testUpdateCardWithPartner(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);

		$ePoint = $this->getPoint();
		$body = $this->getUpdateBody();

		$response = $this->callApi('PUT', 'point/{id}', $body, get: ['id' => $ePoint['id']]);

		$this->assertEquals([400, ['Point::paymentCard.missing']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$response = $this->callApi('PUT', 'point/{id}', $body + ['paymentCard' => TRUE], get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, TRUE], [$response['status'], $response['body']['paymentCard'] ?? NULL], json_encode($response['body']));
		$this->assertEquals(TRUE, $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']])['body']['paymentCard'] ?? NULL, 'la carte est enregistrée');

	}

	/** Sans prestataire de carte, le corps complet peut omettre la carte, l'accepte fausse ou nulle, et la refuse vraie. */
	public function testUpdateCardWithoutPartner(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);

		$ePoint = $this->getPoint();
		$body = $this->getUpdateBody();

		$response = $this->callApi('PUT', 'point/{id}', $body, get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, 'Point relu par API'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		$this->assertCardRefused($ePoint, ['name' => 'Point refusé'] + $body + ['paymentCard' => TRUE]);
		$this->assertCardRefused($ePoint, ['properties' => ['paymentCard'], 'paymentCard' => TRUE]);

		$this->assertEquals('Point relu par API', $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']])['body']['name'], 'un corps refusé n\'enregistre rien');

		foreach([FALSE, NULL] as $paymentCard) {

			$response = $this->callApi('PUT', 'point/{id}', $body + ['paymentCard' => $paymentCard], get: ['id' => $ePoint['id']]);

			$this->assertEquals(200, $response['status'], json_encode($response['body']));
			$this->assertEquals($paymentCard, $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']])['body']['paymentCard'], 'la carte se relit telle qu\'envoyée');

		}

	}

	/** Un point dont la carte est restée vraie après la perte du prestataire se renvoie tel que lu, et la carte coupée ne se rallume pas. */
	public function testUpdateKeepsTheCardOfALostPartner(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);

		$ePoint = $this->getPoint();

		$response = $this->callApi('PUT', 'point/{id}', $this->getUpdateBody() + ['paymentCard' => TRUE], get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, TRUE], [$response['status'], $response['body']['paymentCard'] ?? NULL], json_encode($response['body']));

		// Posé de nouveau, le prestataire des tests oublie les structures reliées
		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);

		$read = $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']])['body'];

		$response = $this->callApi('PUT', 'point/{id}', $read, get: ['id' => $ePoint['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals($read, $this->callApi('GET', 'point/{id}', get: ['id' => $ePoint['id']])['body'], 'rien ne change');

		$this->assertCardRefused($ePoint, ['properties' => ['paymentCard'], 'paymentCard' => TRUE]);

		$response = $this->callApi('PUT', 'point/{id}', ['paymentCard' => FALSE] + $read, get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, FALSE], [$response['status'], $response['body']['paymentCard'] ?? NULL], json_encode($response['body']));

		$this->assertCardRefused($ePoint, $read);

	}

	/** Une modification partielle qui ne nomme pas la carte la refuse, au lieu de l'ignorer derrière un 200. */
	public function testUpdateRefusesTheCardLeftOutOfProperties(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);

		$ePoint = $this->getPoint();

		$response = $this->callApi('PUT', 'point/{id}', ['properties' => ['name'], 'name' => 'Point relu par API', 'paymentCard' => TRUE], get: ['id' => $ePoint['id']]);

		$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

	}

	/** Une structure qui a choisi de n'utiliser aucun prestataire envoie la carte avec le reste du corps, et vraie elle est refusée. */
	public function testUpdateCardWithPartnerNone(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);

		$eConfiguration = \payment\ConfigurationLib::getOrCreateByStructure($this->eStructure);
		// Sans build() : il refuserait ce choix à une structure reliée à un seul prestataire, comme celle du décor
		$eConfiguration['cardPartner'] = \payment\Configuration::NONE;
		\payment\ConfigurationLib::update($eConfiguration, ['cardPartner']);

		$ePoint = $this->getPoint();
		$body = $this->getUpdateBody();

		$response = $this->callApi('PUT', 'point/{id}', $body, get: ['id' => $ePoint['id']]);

		$this->assertEquals([400, ['Point::paymentCard.missing']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$this->assertCardRefused($ePoint, $body + ['paymentCard' => TRUE]);

		$response = $this->callApi('PUT', 'point/{id}', $body + ['paymentCard' => FALSE], get: ['id' => $ePoint['id']]);

		$this->assertEquals([200, FALSE], [$response['status'], $response['body']['paymentCard'] ?? NULL], json_encode($response['body']));

	}

	private function assertCardRefused(Point $ePoint, array $body): void {

		$response = $this->callApi('PUT', 'point/{id}', $body, get: ['id' => $ePoint['id']]);

		$this->assertEquals([400, ['Point::paymentCard.cardPartnerNone']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

	}

	/** Le corps complet d'un point sur place, sans la carte. */
	private function getUpdateBody(): array {

		return [
			'name' => 'Point relu par API',
			'description' => 'Modifié par PointApiTest',
			'place' => 'Place du marché',
			'address' => '1 rue du Test, 63450 Tallende',
			'orderMin' => NULL,
			'shipping' => NULL,
			'shippingUntil' => NULL,
			'paymentOffline' => NULL,
			'paymentTransfer' => NULL,
			'paymentWallet' => NULL
		];

	}

	public function testDelete(): void {

		$create = $this->callApi('POST', 'point', [
			'type' => Point::PLACE,
			'name' => 'Point à supprimer',
			'description' => 'Créé puis supprimé par PointApiTest',
			'place' => 'Nulle part',
			'address' => 'Nulle part'
		]);

		$this->assertEquals(201, $create['status']);

		$response = $this->callApi('DELETE', 'point/{id}', get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status']);

		$read = $this->callApi('GET', 'point/{id}', get: ['id' => $create['body']['id']]);

		$this->assertEquals(404, $read['status']);

	}

	/** Un point de retrait sans lieu ni adresse, plus ancien que la règle, se relit et se modifie. */
	public function testTheReadPointWithoutAddress(): void {

		$get = ['id' => $this->getPoint()['id']];
		$read = $this->callApi('GET', 'point/{id}', get: $get)['body'];

		$this->assertEquals([NULL, NULL], [$read['place'], $read['address']], 'le point du cas n\'a ni lieu ni adresse');

		$response = $this->callApi('PUT', 'point/{id}', body: ['name' => 'Point renommé'] + $read, get: $get);

		$this->assertEquals([200, 'Point renommé'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'point/{id}', body: ['place' => 'Marché', 'address' => '1 rue du Test'] + $read, get: $get);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$response = $this->callApi('PUT', 'point/{id}', body: $read, get: $get);

		$this->assertEquals([400, ['Point::place.notNull', 'Point::address.notNull']], [$response['status'], array_column($response['body'], 'code')], 'le lieu et l\'adresse enregistrés ne se retirent pas');

	}

}
?>

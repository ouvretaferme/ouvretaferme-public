<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * Test bout-en-bout de l'API publique shop\Date (commercialisation/shop/api/Date_0_1beta.a.php),
 * les dates de vente d'une boutique.
 *
 * Une date de vente appartient toujours à la structure qui tient la boutique. La structure de
 * référence en ouvre donc sur ses propres boutiques, et lit sans les écrire celles de la boutique
 * collective qu'elle a rejointe, tenue par la seconde structure du décor.
 *
 * Lancement : dev/test package=shop file=DateApi
 */
class DateApiTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;
	use ShareFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	/**
	 * Boutiques, points, catalogues, dates et participation vivent dans la base commune : tout se pose
	 * dans la transaction du test, la boutique collective chez la seconde structure du décor.
	 */
	private function createShop(\structure\Structure $eStructure, bool $shared, bool $hasPoint = FALSE): Shop {

		// Créée hors requête, avant que le premier appel n'ait posé l'utilisateur en ligne :
		// createdBy resterait nul, que la colonne refuse (cf ApiData::authorized())
		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$eShop = new Shop([
			'name' => 'Boutique API '.uniqid(),
			'fqn' => 'test-api-date-'.uniqid(),
			'structure' => $eStructure,
			'type' => Shop::PRIVATE,
			'shared' => $shared,
			'hasPoint' => $hasPoint,
			'customDisplay' => Shop::LINE,
			'productInput' => Shop::PLUS_MINUS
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

	private function createCatalog(): void {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue API '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		\catalog\CatalogLib::create($eCatalog);
		// CatalogLib::getByStructure() passe par le cache par structure de CatalogCrud : vidé pour voir le catalogue créé
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

	}

	/** Une date de la boutique, livrée dans dix jours, dont les commandes ouvrent demain. */
	private function createDate(Shop $eShop, string $status = Date::ACTIVE, string $orderStart = '+1 day'): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $eShop['structure'],
			'status' => $status,
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift($orderStart)),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog'
		]);

		// La date est une ligne de la structure qui tient la boutique, qui l'écrit et la relit
		return $this->inStructure($eShop['structure'], function() use($eDate) {

			// Sans build() : il jugerait l'ordre des bornes de commande et la livraison que saisit le gérant ; le test les pose dans l'ordre, et éprouve ce qu'on fait de la date, pas sa saisie
			DateLib::create($eDate);

			return Date::model()
				->select(Date::getSelection())
				->whereId($eDate['id'])
				->get();

		});

	}

	/** Une boutique personnelle à points de retrait, avec un point et de quoi remplir un catalogue. */
	private function getOwnShop(): Shop {

		$eShop = $this->createShop($this->eStructure, FALSE, hasPoint: TRUE);

		$ePoint = new Point([
			'structure' => $this->eStructure,
			'name' => 'Point API '.uniqid(),
			'type' => Point::PLACE,
			'status' => Point::ACTIVE,
		]);

		// Sans build() : il jugerait le nom, le lieu, l'adresse et les créneaux que saisit le gérant ; le test pose un mode complet et éprouve son usage, pas sa saisie
		PointLib::create($ePoint);

		$this->createCatalog();

		return $eShop;

	}

	/** Une boutique collective de la seconde structure du décor, rejointe par la structure de référence, avec une date ouverte. */
	private function getJoinedShop(): Shop {

		$eShop = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE);

		$this->joinAsProducer($eShop, $this->eStructure);

		$this->createDate($eShop);

		return $eShop;

	}

	/** Une date close d'une boutique de la structure de référence. */
	private function getClosedDate(): Date {
		return $this->createDate($this->createShop($this->eStructure, FALSE), Date::CLOSED);
	}

	/** Les dates des boutiques de la structure et de celles qu'elle a rejointes, sans celles des autres. */
	public function testList(): void {

		$eShop = $this->createShop($this->eStructure, FALSE);

		$eDate = $this->createDate($eShop);
		$eDateClosed = $this->createDate($eShop, Date::CLOSED);
		$eDateJoined = DateLib::getFutureByShop($this->getJoinedShop())->first();
		$eDateForeign = $this->createDate($this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE));

		$ids = [$eDate['id'], $eDateClosed['id'], $eDateJoined['id'], $eDateForeign['id']];

		$this->assertList([$eDate, $eDateClosed, $eDateJoined], ['ids' => $ids], 'les dates de la structure et de la boutique rejointe, sans celle de la boutique étrangère');
		$this->assertList([$eDate, $eDateClosed], ['ids' => $ids, 'shop' => $eShop['id']], 'le filtre `shop` ne garde que les dates de la boutique');
		$this->assertList([$eDateClosed], ['ids' => $ids, 'status' => Date::CLOSED], 'le filtre `status` ne garde que la date close');

	}

	/** `shopDateList` rend ces dates et leur nombre. */
	private function assertList(array $dates, array $get, string $message): void {

		$response = $this->callApi('GET', 'shopDateList', get: $get);

		$this->assertEquals([200, count($dates), array_map(fn(Date $eDate) => $eDate['id'], $dates)], [$response['status'], $response['body']['count'] ?? NULL, array_column($response['body']['list'] ?? [], 'id')], $message);

	}

	public function testRead(): void {

		$eShop = $this->createShop($this->eStructure, FALSE);
		$eDate = $this->createDate($eShop);

		$response = $this->callApi('GET', 'shopDate/{id}', get: ['id' => $eDate['id']]);

		$this->assertEquals([200, [
			'id' => $eDate['id'],
			'shop' => $eShop['id'],
			'structure' => $this->eStructure['id'],
			'type' => 'private',
			'status' => 'active',
			'orderStartAt' => $eDate['orderStartAt'],
			'orderEndAt' => $eDate['orderEndAt'],
			'deliveryDate' => $eDate['deliveryDate'],
			'description' => NULL,
			'points' => [],
			'catalogs' => [],
			'isOrderable' => FALSE
		]], [$response['status'], $response['body']], 'la date dont les commandes ouvrent demain');

		$response = $this->callApi('GET', 'shopDate/{id}', get: ['id' => $this->createDate($eShop, orderStart: '-1 day')['id']]);

		$this->assertEquals([200, TRUE], [$response['status'], $response['body']['isOrderable'] ?? NULL], 'la date dont les commandes ont ouvert hier se commande');

	}

	/** Les dates de vente d'une boutique collective se lisent par les producteurs qui y vendent. */
	public function testReadJoinedShopDate(): void {

		$eShop = $this->getJoinedShop();
		$eDate = DateLib::getFutureByShop($eShop)->first();

		$response = $this->callApi('GET', 'shopDate/{id}', get: ['id' => $eDate['id']]);

		$this->assertEquals([200, $eDate['id'], $eShop['id'], \structure\FixtureLib::F2], [$response['status'], $response['body']['id'] ?? NULL, $response['body']['shop'] ?? NULL, $response['body']['structure'] ?? NULL], 'la date de la boutique rejointe, tenue par son animateur');

	}

	/** Mais ils ne s'écrivent pas : ouvrir les commandes est le geste de l'animateur. */
	public function testUpdateJoinedShopDateIsRefused(): void {

		$eDate = DateLib::getFutureByShop($this->getJoinedShop())->first();

		$response = $this->callApi('PUT', 'shopDate/{id}', [
			'properties' => ['orderEndAt'],
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+9 days'))
		], get: ['id' => $eDate['id']]);

		$this->assertEquals(403, $response['status']);
		$this->assertEquals('accept_update', $response['body'][0]['code']);
		$this->assertEquals($eDate['orderEndAt'], $this->readOrderEnd($eDate), 'la fin des commandes de l\'animateur n\'a pas bougé');

	}

	private function readOrderEnd(Date $eDate): string {
		return Date::model()->whereId($eDate['id'])->getValue('orderEndAt');
	}

	/**
	 * Le jour d'une date qu'une distribution porte ne change que par la distribution : l'API passe par la même
	 * étape que la page (`Date::deliveryDate.distributed`), et le refus est dit au lieu d'un succès qui laisserait
	 * le jour en place. Une date sans distribution se déplace.
	 */
	public function testUpdateDistributedDayIsRefused(): void {

		$eShop = $this->createShop($this->eStructure, FALSE);
		$eDate = $this->createDate($eShop);
		$eDateFree = $this->createDate($eShop);

		// Sans `build()` : une distribution naît du calendrier d'une AMAP, jamais d'un formulaire qui la décrit. Le
		// cas n'éprouve que `Date::deliveryDate.distributed`, qui lit la seule existence d'une distribution sur la date.
		\amap\DistributionLib::create(new \amap\Distribution([
			'amap' => $this->eStructure,
			'shopDate' => $eDate
		]));

		$deliveryDate = date('Y-m-d', \Clock::shift('+11 days'));

		$response = $this->callApi('PUT', 'shopDate/{id}', [
			'properties' => ['deliveryDate'],
			'deliveryDate' => $deliveryDate
		], get: ['id' => $eDate['id']]);

		$this->assertEquals(400, $response['status'], 'le jour d\'une date distribuée change par l\'API');
		$this->assertEquals('Date::deliveryDate.distributed', $response['body'][0]['code']);
		$this->assertEquals($eDate['deliveryDate'], DateLib::getById($eDate['id'])['deliveryDate'], 'le jour d\'une date distribuée est écrit');

		$response = $this->callApi('PUT', 'shopDate/{id}', [
			'properties' => ['deliveryDate'],
			'deliveryDate' => $deliveryDate
		], get: ['id' => $eDateFree['id']]);

		$this->assertEquals(200, $response['status'], 'le jour d\'une date libre ne change plus par l\'API');
		$this->assertEquals($deliveryDate, DateLib::getById($eDateFree['id'])['deliveryDate'], 'le jour d\'une date libre n\'est pas écrit');

	}

	/**
	 * Une date close ne veut plus être modifiée, même par la structure qui la tient : la règle est
	 * dans Date::acceptUpdate(), et c'est ModuleApi::update() qui l'appelle. Rien dans la ressource
	 * ne la répète, ce test vérifie donc que la chaîne fonctionne de bout en bout.
	 */
	public function testUpdateClosedDateIsRefused(): void {

		$eDate = $this->getClosedDate();

		$this->assertTrue($eDate->notEmpty(), 'la date close du décor n\'a pas été écrite');

		$response = $this->callApi('PUT', 'shopDate/{id}', [
			'properties' => ['orderEndAt'],
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+9 days'))
		], get: ['id' => $eDate['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_update', $response['body'][0]['code']);
		$this->assertEquals(DevObserverUi::apiRoutes()['PUT shopDate/{id}']['precondition']['accept_update'], $response['body'][0]['message'] ?? NULL);
		$this->assertEquals($eDate['orderEndAt'], $this->readOrderEnd($eDate), 'la fin des commandes de la date close n\'a pas bougé');

		// Témoin : la même écriture passe sur une date qui n'est pas close
		$eDateActive = $this->createDate($this->createShop($this->eStructure, FALSE));
		$orderEndAt = date('Y-m-d H:i:00', \Clock::shift('+9 days'));

		$response = $this->callApi('PUT', 'shopDate/{id}', [
			'properties' => ['orderEndAt'],
			'orderEndAt' => $orderEndAt
		], get: ['id' => $eDateActive['id']]);

		$this->assertEquals([200, $orderEndAt], [$response['status'], $this->readOrderEnd($eDateActive)], 'la fin des commandes d\'une date active se repousse');

	}

	/**
	 * Le partage des rôles entre les deux familles de méthodes : acceptWrite() ne parle que de l'état
	 * de la date, canWrite() que des droits du demandeur. Les trois verbes d'écriture héritent du
	 * premier, et la création est la seule à en être coupée, faute de statut sur un élément à naître.
	 */
	public function testAcceptWrite(): void {

		$eDateClosed = $this->getClosedDate();

		$this->assertTrue($eDateClosed->notEmpty(), 'la date close du décor n\'a pas été écrite');

		$this->assertFalse($eDateClosed->acceptWrite());
		$this->assertFalse($eDateClosed->acceptUpdate());
		$this->assertFalse($eDateClosed->acceptDelete());

		// Datée : acceptDelete() distingue désormais les deux, la ligne En continu ne se supprime pas
		$eDateActive = $this->createDate($this->createShop($this->eStructure, FALSE));

		$this->assertTrue($eDateActive->notEmpty(), 'aucune date de vente datée et active sur la structure de référence');

		$this->assertTrue($eDateActive->acceptWrite());
		$this->assertTrue($eDateActive->acceptUpdate());
		$this->assertTrue($eDateActive->acceptDelete());
		$this->assertTrue($eDateActive->acceptCopy(), 'une date datée se copie');

		// Une date à naître n'a pas de statut : acceptCreate() ne doit pas aller le chercher
		$this->assertTrue(new Date(['structure' => $this->eStructure])->acceptCreate());

	}

	/**
	 * La ligne En continu porte les commandes de toute la boutique et rien ne la recrée à
	 * l'identique : elle s'écrit et se ferme, elle ne se supprime pas.
	 */
	public function testContinuousIsNotDeletable(): void {

		$eShop = $this->createEmptyShop();

		$response = $this->callApi('POST', 'shopDate', [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop),
			'continuous' => TRUE
		]);

		$this->assertEquals(201, $response['status']);

		$eDate = Date::model()
			->select(Date::getSelection())
			->whereId($response['body']['id'])
			->get();

		$this->assertEquals(NULL, $eDate['deliveryDate']);

		$this->assertTrue($eDate->acceptWrite(), 'la ligne En continu se paramètre');
		$this->assertTrue($eDate->acceptUpdate());
		$this->assertFalse($eDate->acceptDelete(), 'la ligne En continu ne se supprime pas');
		$this->assertFalse($eDate->acceptCopy(), 'la ligne En continu ne se copie pas : elle n\'a pas de date à partir de laquelle compter');

	}

	/**
	 * Le menu d'une date ne propose de la mettre hors ligne ou en ligne qu'à qui gère la structure (`Date::canWrite()`),
	 * et seulement tant qu'elle n'est pas close (`Date::acceptWrite()`). Sont joués ici le gérant et l'absence de membre
	 * connecté ; `ShopRoleGuardApiTest` joue le droit d'une vendeuse, par `PUT shopDate/{id}`.
	 */
	public function testMenuRendering(): void {

		$eShop = $this->createShop($this->eStructure, FALSE);

		$eDate = $this->createDate($eShop);
		$eDateInactive = $this->createDate($eShop, Date::INACTIVE);
		$eDateClosed = $this->createDate($eShop, Date::CLOSED);

		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->assertEquals([Date::INACTIVE], $this->getStatusProposed($eShop, $eDate), 'le gérant peut mettre hors ligne une date active');
		$this->assertEquals([Date::ACTIVE], $this->getStatusProposed($eShop, $eDateInactive), 'le gérant peut remettre en ligne une date inactive');
		$this->assertEquals([], $this->getStatusProposed($eShop, $eDateClosed), 'une date close ne change plus d\'état');

		\user\ConnectionLib::setOnline(new \user\User());

		$this->assertEquals([], $this->getStatusProposed($eShop, $eDate), 'sans membre connecté, le menu ne propose aucun changement d\'état');

	}

	/** Les états que le menu de la date propose de lui donner. */
	private function getStatusProposed(Shop $eShop, Date $eDate): array {

		$html = new DateUi()->getMenu($this->eStructure, $eShop, $eDate, 0);

		preg_match_all('/<a data-ajax="\/shop\/date:doUpdateStatus" post-id="'.$eDate['id'].'" post-status="([^"]*)"/', $html, $matches);

		return $matches[1];

	}

	public function testCreate(): void {

		$eShop = $this->getOwnShop();

		$catalogs = $this->getCatalogIds($eShop);
		$points = Point::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereStatus(Point::ACTIVE)
			->sort(['id' => SORT_DESC])
			->getCollection(0, 1)
			->getIds();

		$this->assertEquals(1, count($points), 'prémisse : le point de retrait du décor est écrit');

		$input = [
			'catalogs' => $catalogs,
			'orderStartAt' => date('Y-m-d H:i:00', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:00', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
			'points' => $points
		];

		$response = $this->callApi('POST', 'shopDate', ['shop' => $eShop['id'], 'source' => 'date-catalog'] + $input);

		$this->assertEquals(201, $response['status']);
		$this->assertEquals($eShop['id'], $response['body']['shop']);
		$this->assertEquals(Date::ACTIVE, $response['body']['status']);

		$eDate = Date::model()
			->select(array_keys($input))
			->whereId($response['body']['id'])
			->get();

		$this->assertEquals($input, $eDate->extracts(array_keys($input)), 'la période, la livraison, le catalogue et le point envoyés sont écrits');

	}

	/**
	 * Un catalogue se nomme par son identifiant : `true`, égal à tous, en prendrait que le client n'a pas nommés. Le refus
	 * vaut à la création comme à la modification, et l'identifiant en texte passe toujours.
	 */
	public function testCatalogsAreNamedByTheirId(): void {

		$eShop = $this->createEmptyShop();
		// Un second catalogue : `[<le premier>, true]` les prendrait tous les deux
		$this->createCatalog();

		$catalogs = $this->getCatalogIds($eShop);

		$input = [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'orderStartAt' => date('Y-m-d H:i:00', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:00', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
		];

		$response = $this->callApi('POST', 'shopDate', $input + ['catalogs' => [(string)$catalogs[0]]]);

		$this->assertEquals([201, $catalogs], [$response['status'], $response['body']['catalogs'] ?? NULL], 'un identifiant en texte');

		$eDate = new Date(['id' => $response['body']['id']]);

		foreach([
			'[true]' => [TRUE],
			'true par catalogue de la boutique' => array_fill(0, \catalog\CatalogLib::getForShop($eShop, $eShop['type'])->count(), TRUE),
			'un catalogue nommé et true' => [$catalogs[0], TRUE],
			'un texte' => ['abc'],
			'une liste de listes' => [$catalogs]
		] as $label => $value) {

			$response = $this->callApi('POST', 'shopDate', $input + ['catalogs' => $value]);

			$this->assertEquals([400, ['Date::catalogs.ids']], [$response['status'], array_column($response['body'], 'code')], 'création, '.$label);

			$response = $this->callApi('PUT', 'shopDate/{id}', ['properties' => ['catalogs'], 'catalogs' => $value], get: ['id' => $eDate['id']]);

			$this->assertEquals([400, ['Date::catalogs.ids']], [$response['status'], array_column($response['body'], 'code')], 'modification, '.$label);

		}

		$this->assertEquals([$eDate['id']], Date::model()->whereShop($eShop)->getColumn('id'), 'aucune vente n\'est créée par un envoi refusé');
		$this->assertEquals($catalogs, Date::model()->whereId($eDate['id'])->getValue('catalogs'), 'les catalogues de la vente n\'ont pas bougé');

	}

	/** Un champ calculé à la lecture se refuse à la création, sans écrire de date. */
	public function testCreateRefusesAnUnwrittenField(): void {

		$eShop = $this->createEmptyShop();
		$body = [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop),
			'continuous' => TRUE
		];
		$count = fn(): int => Date::model()->whereShop($eShop)->count();

		$response = $this->callApi('POST', 'shopDate', ['isOrderable' => TRUE] + $body);

		$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
		$this->assertEquals(0, $count(), 'le refus n\'écrit aucune date');

		$response = $this->callApi('POST', 'shopDate', ['isOrderable' => NULL] + $body);

		$this->assertEquals([201, 1], [$response['status'], $count()], json_encode($response['body']));

	}

	/** La création lit `shop`, que la modification n'écrit pas : une autre boutique s'y refuse, et celle relue passe. */
	public function testUpdateKeepsTheShop(): void {

		$eShop = $this->createShop($this->eStructure, FALSE);
		$eShopOther = $this->createShop($this->eStructure, FALSE);
		$eDate = $this->createDate($eShop);
		$orderEndAt = date('Y-m-d H:i:00', \Clock::shift('+9 days'));

		foreach([[$eShopOther, [400, 'property_not_written']], [$eShop, [200, NULL]]] as [$eShopSent, $expected]) {

			$response = $this->callApi('PUT', 'shopDate/{id}', [
				'properties' => ['orderEndAt'],
				'orderEndAt' => $orderEndAt,
				'shop' => $eShopSent['id']
			], get: ['id' => $eDate['id']]);

			$this->assertEquals($expected, [$response['status'], $response['body'][0]['code'] ?? NULL], json_encode($response['body']));

		}

		$this->assertEquals($eShop['id'], Date::model()->select('shop')->whereId($eDate)->get()['shop']['id'], 'la date reste dans sa boutique');

	}

	/** Le mode produit par produit lit les quantités dans $_POST : l'API le refuse plutôt que de l'ignorer. */
	public function testCreateDirectSourceIsRefused(): void {

		$eShop = $this->getOwnShop();

		$response = $this->callApi('POST', 'shopDate', [
			'shop' => $eShop['id'],
			'source' => 'date-direct',
			'catalogs' => [],
			'orderStartAt' => \Clock::datetime(),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days'))
		]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('source_not_allowed', $response['body'][0]['code']);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST shopDate']['precondition']['source_not_allowed'], $response['body'][0]['message'] ?? NULL);

	}

	/** Une date de vente ne s'ouvre que sur une boutique que l'on possède. */
	public function testCreateOnJoinedShopIsRefused(): void {

		$eShop = $this->getJoinedShop();

		$response = $this->callApi('POST', 'shopDate', [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => [],
			'orderStartAt' => \Clock::datetime(),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days'))
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_shop', $response['body'][0]['code']);

	}

	/**
	 * Une boutique neuve, sans aucune date de vente, et un catalogue pour la remplir : les tests de la
	 * ligne En continu ont besoin de partir d'une boutique qui n'en porte pas.
	 */
	private function createEmptyShop(): Shop {

		$this->createCatalog();

		return $this->createShop($this->eStructure, FALSE);

	}

	private function getCatalogIds(Shop $eShop): array {

		$cCatalog = \catalog\CatalogLib::getForShop($eShop, $eShop['type']);

		if($cCatalog->empty()) {
			throw new \Exception('Le catalogue du décor n\'a pas été écrit : la ligne En continu ne peut pas se monter');
		}

		return [$cCatalog->first()['id']];

	}

	/**
	 * `"false"` et tout ce qui n'est pas un booléen se refusent, sous ce seul motif : lus comme vrais, ils ouvriraient une
	 * vente en continu et perdraient les dates envoyées. Ce que l'écran poste, `"0"` et `"1"`, passe toujours.
	 */
	public function testCreateContinuousIsBoolean(): void {

		$eShop = $this->createEmptyShop();

		$input = [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop),
			'orderStartAt' => date('Y-m-d H:i:00', \Clock::shift('+1 day')),
			'orderEndAt' => date('Y-m-d H:i:00', \Clock::shift('+7 days')),
			'deliveryDate' => date('Y-m-d', \Clock::shift('+10 days')),
		];

		foreach(['"false"' => 'false', '"non"' => 'non', '"abc"' => 'abc', '[1]' => [1], '[]' => [], '2' => 2] as $label => $value) {

			$response = $this->callApi('POST', 'shopDate', $input + ['continuous' => $value]);

			$this->assertEquals([400, ['Date::continuous.check']], [$response['status'], array_column($response['body'], 'code')], $label.' n\'est pas un booléen');

		}

		$this->assertEquals(0, Date::model()->whereShop($eShop)->count(), 'aucune vente n\'est créée par un envoi refusé');

		foreach(['false' => FALSE, '"0"' => '0', 'null' => NULL] as $label => $value) {

			$response = $this->callApi('POST', 'shopDate', $input + ['continuous' => $value]);

			$this->assertEquals([201, $input['deliveryDate']], [$response['status'], $response['body']['deliveryDate'] ?? NULL], $label.' ouvre une vente à la date envoyée');

		}

		$response = $this->callApi('POST', 'shopDate', $input + ['continuous' => '1']);

		$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], 'une vente en continu refuse les dates, qu\'elle n\'écrit pas');
		$this->assertTrue(DateLib::getAlwaysByShop($eShop)->empty(), 'le refus n\'écrit pas la vente en continu');

		$response = $this->callApi('POST', 'shopDate', ['orderStartAt' => NULL, 'orderEndAt' => NULL, 'deliveryDate' => NULL, 'continuous' => '1'] + $input);

		$this->assertEquals([201, NULL], [$response['status'], $response['body']['deliveryDate'] ?? NULL], '"1" ouvre la vente en continu');
		$this->assertEquals(1, DateLib::getAlwaysByShop($eShop)->notEmpty() ? 1 : 0, 'la vente en continu est écrite');

	}

	/**
	 * La ligne En continu se demande par 'continuous', et non plus en omettant les dates : avant le
	 * 2026-09-12 c'est le mode de la boutique qui en décidait.
	 */
	public function testCreateContinuous(): void {

		$eShop = $this->createEmptyShop();

		$response = $this->callApi('POST', 'shopDate', [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop),
			'continuous' => TRUE
		]);

		$this->assertEquals(201, $response['status']);
		$this->assertEquals(NULL, $response['body']['deliveryDate']);
		$this->assertEquals(NULL, $response['body']['orderStartAt']);
		$this->assertEquals(NULL, $response['body']['orderEndAt']);

	}

	/**
	 * Sans 'continuous', les trois clés de date redeviennent exigibles : c'est la rupture assumée du
	 * lot, et elle doit se voir plutôt que de créer une ligne En continu par mégarde.
	 */
	public function testCreateWithoutContinuousStillRequiresDates(): void {

		$eShop = $this->createEmptyShop();

		$response = $this->callApi('POST', 'shopDate', [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop)
		]);

		$this->assertEquals(400, $response['status']);

		$codes = array_column($response['body'], 'code');

		foreach(['Date::deliveryDate.missing', 'Date::orderStartAt.missing', 'Date::orderEndAt.missing'] as $code) {
			$this->assertTrue(in_array($code, $codes), 'le corps sans date remonte '.$code.', trouvé : '.implode(', ', $codes));
		}

	}

	/** Une boutique ne vend En continu que d'une seule façon : la seconde ligne est refusée. */
	public function testCreateSecondContinuousIsRefused(): void {

		$eShop = $this->createEmptyShop();

		$body = [
			'shop' => $eShop['id'],
			'source' => 'date-catalog',
			'catalogs' => $this->getCatalogIds($eShop),
			'continuous' => TRUE
		];

		$this->assertEquals(201, $this->callApi('POST', 'shopDate', $body)['status']);

		$response = $this->callApi('POST', 'shopDate', $body);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Date::continuous.unique', $response['body'][0]['code']);

	}

	/** Une livraison passée se corrige encore, sauf son jour et la fin des commandes qui le précède. */
	public function testTheReadPastDateIsCorrected(): void {

		$eDate = $this->createDate($this->createShop($this->eStructure, FALSE));
		$get = ['id' => $eDate['id']];
		$day = fn(int $days): string => date('Y-m-d', \Clock::shift('-'.$days.' days'));

		// Par le modèle : le jour d'une livraison passe, il ne se saisit pas passé
		Date::model()->update($eDate, ['orderStartAt' => $day(10).' 08:00:00', 'orderEndAt' => $day(5).' 08:00:00', 'deliveryDate' => $day(3)]);

		$read = $this->callApi('GET', 'shopDate/{id}', get: $get)['body'];
		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['description' => '<p>Livraison reportée à 18 h</p>'] + $read, get: $get);

		$this->assertEquals([200, $day(3)], [$response['status'], $response['body']['deliveryDate'] ?? NULL], json_encode($response['body']));
		$this->assertTrue(str_contains($response['body']['description'] ?? '', 'Livraison reportée à 18 h'), 'la description est corrigée');

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['deliveryDate' => $day(2)] + $read, get: $get);

		$this->assertEquals([400, ['Date::deliveryDate.expired']], [$response['status'], array_column($response['body'], 'code')], 'un autre jour passé');

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['orderEndAt' => $day(4).' 08:00:00'] + $read, get: $get);

		$this->assertEquals([400, ['Date::deliveryDate.expired']], [$response['status'], array_column($response['body'], 'code')], 'la fin des commandes change, le jour se juge');

	}

	/** Une liste de catalogues vide dit une vente sur catalogue, et null une vente directe : la date relue garde la sienne. */
	public function testTheReadDateKeepsItsEmptyCatalogs(): void {

		$eDate = $this->createDate($this->createShop($this->eStructure, FALSE));
		$get = ['id' => $eDate['id']];
		$getDate = fn(): Date => DateLib::getById($eDate['id']);

		$read = $this->callApi('GET', 'shopDate/{id}', get: $get)['body'];

		$this->assertEquals([], $read['catalogs']);

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['description' => '<p>Relue</p>'] + $read, get: $get);
		$this->assertEquals([200, []], [$response['status'], $response['body']['catalogs'] ?? NULL], json_encode($response['body']));
		$this->assertTrue($getDate()->isCatalog(), 'la date vend toujours sur catalogue');

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['catalogs' => [999999999]] + $read, get: $get);
		$this->assertEquals([400, ['Date::catalogs.source']], [$response['status'], array_column($response['body'], 'code')], 'un catalogue inconnu se refuse encore');

		$response = $this->callApi('PUT', 'shopDate/{id}', body: ['catalogs' => NULL] + $read, get: $get);
		$this->assertEquals([200, FALSE], [$response['status'], $getDate()->isCatalog()], 'null demande la vente directe');

		$eDateScreen = $getDate();
		$eDateScreen['catalogs'] = [];

		$eDateScreen->build(['catalogs'], ['catalogs' => []], new \PropertyList('update'));
		$this->assertEquals(NULL, $eDateScreen['catalogs'], 'l\'écran passe la date en vente directe, comme avant');

	}

}
?>

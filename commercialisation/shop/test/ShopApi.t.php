<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * Test bout-en-bout de l'API publique shop\Shop (commercialisation/shop/api/Shop_0_1beta.a.php).
 *
 * Le cœur de ce que ce test vérifie est la double appartenance : la structure de référence possède
 * ses propres boutiques et participe à au moins une boutique collective tenue par une autre
 * structure. Les deux sortent de shopList, avec des droits qui ne sont pas les mêmes.
 *
 * Lancement : dev/test package=shop file=ShopApi
 */
class ShopApiTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;
	use \structure\StructureConnectionFixture;
	use ShareFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	/**
	 * Les boutiques vivent dans la base commune : celles de la structure de référence comme celles de
	 * la seconde structure du décor se posent dans la transaction du test.
	 */
	private function createShop(\structure\Structure $eStructure, bool $shared): Shop {

		// `createdBy` se date de l'utilisateur en ligne, que la colonne exige
		\user\ConnectionLib::setOnline($this->getAdmin());

		$eShop = new Shop([
			'name' => 'Boutique API '.uniqid(),
			'fqn' => 'test-api-shop-'.uniqid(),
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

	/** Une boutique personnelle que la structure de référence possède. */
	private function getOwnedShop(): Shop {
		return $this->createShop($this->eStructure, FALSE);
	}

	/** Une boutique collective de la seconde structure du décor, que la structure de référence a rejointe. */
	private function getJoinedShop(): Shop {

		$eShop = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE);

		$this->joinAsProducer($eShop, $this->eStructure);

		return $eShop;

	}

	/** Un appel sous le jeton de la structure qui tient la boutique. */
	private function callApiAsOwner(Shop $eShop, string $method, string $route, array $get = []): array {

		$tokenInitial = \api\ApiSetting::$devAccessToken;

		try {

			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($eShop['structure']['id']);

			return $this->callApi($method, $route, get: $get);

		} finally {
			\api\ApiSetting::$devAccessToken = $tokenInitial;
		}

	}

	/** Une date de la boutique, livrée dans dix jours. */
	private function createDate(Shop $eShop, string $status): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $eShop['structure'],
			'status' => $status,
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

	/** Un catalogue de la structure posé sur l'étal de la boutique. */
	private function createRange(Shop $eShop, \structure\Structure $eStructure): Range {

		$eCatalog = new \catalog\Catalog(['structure' => $eStructure]);
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Catalogue étal '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));

		\catalog\CatalogLib::create($eCatalog);

		$eRange = new Range([
			'shop' => $eShop,
			'structure' => $eStructure,
			'catalog' => $eCatalog,
			'status' => Range::MANUAL,
			'cDate' => new \Collection()
		]);

		// Sans build() : il jugerait le catalogue et les dates que poste le formulaire ; le test pose le catalogue de la
		// structure, sans date, et n'éprouve que sa lecture
		RangeLib::create($eRange);

		return $eRange;

	}

	/** Un rayon de la boutique. */
	private function createDepartment(Shop $eShop): Department {

		$eDepartment = new Department(['shop' => $eShop, 'name' => 'Rayon '.uniqid(), 'icon' => NULL]);

		// Sans build() : il jugerait le nom et l'icône que saisit l'animateur, que le test fixe à des valeurs valides
		DepartmentLib::create($eDepartment);

		return $eDepartment;

	}

	/** La réponse d'une liste : son statut, son total et les identifiants qu'elle rend. */
	private function readList(array $response): array {
		return [$response['status'], $response['body']['count'] ?? NULL, array_column($response['body']['list'] ?? [], 'id')];
	}

	/** Les boutiques possédées et rejointes sortent, chacune avec son rôle, sans celle d'une autre structure. */
	public function testList(): void {

		$eShop = $this->getOwnedShop();
		$eShopJoined = $this->getJoinedShop();
		$eShopForeign = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), TRUE);

		$response = $this->callApi('GET', 'shopList', get: ['ids' => [$eShop['id'], $eShopJoined['id'], $eShopForeign['id']]]);

		$this->assertEquals([200, 2, [$eShop['id'], $eShopJoined['id']]], $this->readList($response), 'la boutique possédée et la boutique rejointe, sans celle qui n\'est ni l\'une ni l\'autre');
		$this->assertEquals(['owner', 'participant'], array_column($response['body']['list'], 'role'), 'chacune avec le rôle qu\'y tient la structure');

	}

	/** Les boutiques possédées sortent avec le rôle de propriétaire. */
	public function testListRoleOwner(): void {

		$eShop = $this->getOwnedShop();

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('owner', $response['body']['role']);

	}

	/** Une boutique rejointe se lit, et se signale comme telle. */
	public function testReadJoinedShop(): void {

		$eShop = $this->getJoinedShop();

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('participant', $response['body']['role']);
		$this->assertEquals(TRUE, $response['body']['shared']);

	}

	public function testCreatedByIsNeverExposed(): void {

		$eShop = $this->getJoinedShop();

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals([200, $eShop['id']], [$response['status'], $response['body']['id'] ?? NULL], 'témoin : la boutique est rendue');
		$this->assertFalse(array_key_exists('createdBy', $response['body']), 'le participant ne lit pas la personne qui l\'a créée');

		$response = $this->callApiAsOwner($eShop, 'GET', 'shop/{id}', ['id' => $eShop['id']]);

		$this->assertEquals([200, $eShop['id']], [$response['status'], $response['body']['id'] ?? NULL], 'témoin : la boutique est rendue à l\'animateur');
		$this->assertFalse(array_key_exists('createdBy', $response['body']), 'l\'animateur ne la lit pas non plus');

	}

	/** Une boutique d'une structure tierce, non rejointe, n'existe pas pour le jeton. */
	public function testReadForeignShop(): void {

		$eShop = $this->createShop(\structure\StructureLib::getById(\structure\FixtureLib::F2), FALSE);

		$this->assertFalse(in_array($eShop['id'], ShopLib::getVisibleIdsByStructure($this->eStructure)), 'la boutique de la seconde structure est visible de la structure de référence');

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals(404, $response['status']);

	}

	public function testUpdateOwnedShop(): void {

		$eShop = $this->getOwnedShop();

		$response = $this->callApi('PUT', 'shop/{id}', [
			'properties' => ['name'],
			'name' => 'Boutique modifiée par API'
		], get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('Boutique modifiée par API', $response['body']['name']);
		$this->assertEquals('Boutique modifiée par API', $this->readName($eShop), 'le nom est écrit');

	}

	private function readName(Shop $eShop): string {
		return Shop::model()->whereId($eShop['id'])->getValue('name');
	}

	/**
	 * La liste des clients à qui la boutique se limite, posée par l'API avec un client de la structure et un d'une autre :
	 * l'écriture va au bout, garde le premier et écarte le second (`CustomerLib::buildCollection()`), comme l'écran.
	 */
	public function testUpdateRestrictionsDiscardsForeignCustomer(): void {

		$eShop = $this->getOwnedShop();

		$eCustomer = $this->createCustomer($this->eStructure);
		$eCustomerForeign = $this->createCustomer(\structure\StructureLib::getById(\structure\FixtureLib::F2));

		$response = $this->callApi('PUT', 'shop/{id}', [
			'properties' => ['limitCustomers'],
			'limitCustomers' => [$eCustomer['id'], $eCustomerForeign['id']],
		], get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([$eCustomer['id']], Shop::model()->select(['limitCustomers'])->whereId($eShop['id'])->get()['limitCustomers'], 'le client de la structure est gardé, celui de l\'autre écarté');

	}

	/**
	 * Une liste dont ni client ni groupe n'est gardé se refuse : enregistrée vide, elle ouvrirait à tous une boutique
	 * réservée. Ce que la boutique réserve reste en place, et un client qui n'est pas autorisé ne la lit toujours pas.
	 */
	public function testUpdateRestrictionsRefusesListWithoutKnownCustomer(): void {

		$eShop = $this->getOwnedShop();

		$eUser = \user\UserLib::getByEmail('decor.a1.referent@example.org');
		$eUserOutside = \user\UserLib::getByEmail('decor.sans.structure@example.org');

		if($this->assertDecorPresent($eUser->notEmpty() and $eUserOutside->notEmpty(), 'deux comptes du décor sans fiche client dans la structure') === FALSE) {
			return;
		}

		$eCustomer = $this->createCustomer($this->eStructure, $eUser);
		$this->createCustomer($this->eStructure, $eUserOutside);

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$eCustomerGroup = $this->createCustomerGroup($this->eStructure, \selling\CustomerGroup::PRIVATE);

		$foreign = [
			'limitCustomers' => ['un client d\'une autre structure' => [$this->createCustomer($eStructureForeign)['id']]],
			'limitGroups' => [
				'un groupe d\'une autre structure' => [$this->createCustomerGroup($eStructureForeign, \selling\CustomerGroup::PRIVATE)['id']],
				'un groupe de professionnels, pour une boutique aux particuliers' => [$this->createCustomerGroup($this->eStructure, \selling\CustomerGroup::PRO)['id']]
			]
		];

		foreach([
			'limitCustomers' => ['limitCustomers' => [$eCustomer['id']], 'limitGroups' => []],
			'limitGroups' => ['limitCustomers' => [], 'limitGroups' => [$eCustomerGroup['id']]],
			'les deux listes' => ['limitCustomers' => [$eCustomer['id']], 'limitGroups' => [$eCustomerGroup['id']]]
		] as $case => $restrictions) {

			$this->assertEquals([200, $restrictions], [$this->updateRestrictions($eShop, $restrictions)['status'], $this->readRestrictions($eShop)], 'témoin : '.$case.' réserve la boutique');
			$this->assertFalse($this->isReadBy($eShop, $eUserOutside), 'témoin : '.$case.', un client qui n\'est pas autorisé ne lit pas la boutique');

			foreach($foreign as $property => $lists) {

				foreach($lists + ['un identifiant inconnu' => [999999999], 'un texte' => 'abc', 'un texte vide' => '', 'une liste de textes' => ['abc'], 'true' => TRUE, 'false' => FALSE] as $label => $value) {

					$response = $this->updateRestrictions($eShop, [$property => $value]);

					$this->assertEquals([400, ['Shop::'.$property.'.collection']], [$response['status'], array_column($response['body'], 'code')], $case.', '.$property.' avec '.$label);
					$this->assertEquals($restrictions, $this->readRestrictions($eShop), $case.', '.$property.' avec '.$label.' : les listes n\'ont pas bougé');

				}

			}

			$this->assertFalse($this->isReadBy($eShop, $eUserOutside), $case.' : après les refus, un client qui n\'est pas autorisé ne lit toujours pas la boutique');

		}

		$this->assertTrue($this->isReadBy($eShop, $eUser), 'le client autorisé lit toujours la boutique');

	}

	/** Un identifiant en texte reste un identifiant, et seule une liste envoyée vide ouvre la boutique à tous. */
	public function testUpdateRestrictionsOpensOnEmptyList(): void {

		$eShop = $this->getOwnedShop();
		$eCustomer = $this->createCustomer($this->eStructure);
		$eCustomerGroup = $this->createCustomerGroup($this->eStructure, \selling\CustomerGroup::PRIVATE);

		foreach(['[]' => [], 'null' => NULL] as $label => $empty) {

			$response = $this->updateRestrictions($eShop, ['limitCustomers' => [(string)$eCustomer['id']], 'limitGroups' => [(string)$eCustomerGroup['id']]]);

			$this->assertEquals([200, ['limitCustomers' => [$eCustomer['id']], 'limitGroups' => [$eCustomerGroup['id']]]], [$response['status'], $this->readRestrictions($eShop)], 'un identifiant en texte est gardé');
			$this->assertFalse($this->isReadBy($eShop, new \user\User()), 'un visiteur ne lit pas la boutique réservée');

			$response = $this->updateRestrictions($eShop, ['limitCustomers' => $empty, 'limitGroups' => $empty]);

			$this->assertEquals([200, ['limitCustomers' => [], 'limitGroups' => []]], [$response['status'], $this->readRestrictions($eShop)], $label.' vide les deux listes');
			$this->assertTrue($this->isReadBy($eShop, new \user\User()), $label.' ouvre la boutique à tous');

		}

	}

	private function updateRestrictions(Shop $eShop, array $restrictions): array {
		return $this->callApi('PUT', 'shop/{id}', ['properties' => array_keys($restrictions)] + $restrictions, get: ['id' => $eShop['id']]);
	}

	private function readRestrictions(Shop $eShop): array {
		return Shop::model()->select(['limitCustomers', 'limitGroups'])->whereId($eShop['id'])->get()->extracts(['limitCustomers', 'limitGroups']);
	}

	/** La page publique des ventes de la boutique s'ouvre à `$eUser`, ou se refuse. */
	private function isReadBy(Shop $eShop, \user\User $eUser): bool {

		$thrown = $this->replayPage('shop/public', '/shop/public/{fqn}:dates', 'GET', $eUser, ['fqn' => $eShop['fqn']]);

		$isRead = $thrown instanceof \ViewAction;

		if($isRead === FALSE) {
			$this->assertTrue($thrown instanceof \NotAllowedAction, 'la page refuse par son droit et non par une panne : '.$this->describeThrown($thrown));
		}

		return $isRead;

	}

	private function createCustomerGroup(\structure\Structure $eStructure, string $type): \selling\CustomerGroup {

		$eCustomerGroup = new \selling\CustomerGroup([
			'structure' => $eStructure,
			'name' => 'Groupe API '.uniqid(),
			'type' => $type,
		]);

		// Sans build() : il jugerait le nom saisi, que le test fixe à une valeur valide
		\selling\CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** Un client particulier de la structure, sans compte sauf si `$eUser` est donné. */
	private function createCustomer(\structure\Structure $eStructure, \user\User $eUser = new \user\User()): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'user' => $eUser,
			'firstName' => 'Client',
			'lastName' => 'API '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : il jugerait le nom et l'adresse saisis, que le test fixe à des valeurs valides
		\selling\CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/**
	 * Une boutique supprimée ne s'écrit plus, et c'est son état qui le dit, donc un accept*. L'API ne la
	 * trouve déjà pas, son modèle écartant le statut supprimé : la garde d'état vaut pour le jour où une
	 * route la trouverait.
	 */
	public function testUpdateDeletedShopIsRefused(): void {

		$eShop = $this->getOwnedShop();
		$eShop['status'] = Shop::DELETED;

		// Sans ShopLib::delete() : une boutique sans créneau s'efface de la base au lieu de passer au statut supprimé, et c'est le statut que le cas éprouve
		Shop::model()
			->select(['status'])
			->update($eShop);

		$this->assertFalse($eShop->acceptUpdate(), 'une boutique supprimée accepte encore une modification');
		$this->assertFalse($eShop->assertUpdate(), 'une boutique supprimée se propose encore à la modification');
		$this->assertFalse(new Department(['shop' => $eShop])->acceptUpdate(), 'le rayon d\'une boutique supprimée accepte encore une modification');
		$this->assertFalse(new Share(['shop' => $eShop])->acceptDelete(), 'le partage d\'une boutique supprimée accepte encore un retrait');

		$response = $this->callApi('PUT', 'shop/{id}', [
			'properties' => ['name'],
			'name' => 'Tentative sur une boutique supprimée'
		], get: ['id' => $eShop['id']]);

		$this->assertEquals(404, $response['status']);

	}

	/** Un participant lit la boutique collective mais ne l'écrit pas : elle est à son animateur. */
	public function testUpdateJoinedShopIsRefused(): void {

		$eShop = $this->getJoinedShop();

		$response = $this->callApi('PUT', 'shop/{id}', [
			'properties' => ['name'],
			'name' => 'Tentative de renommage'
		], get: ['id' => $eShop['id']]);

		$this->assertEquals(403, $response['status']);
		$this->assertEquals('accept_update', $response['body'][0]['code']);
		$this->assertEquals($eShop['name'], $this->readName($eShop), 'la boutique de l\'animateur garde son nom');

	}

	/** La liste des participants est réservée à l'animateur. */
	public function testSharesListOnJoinedShopIsRefused(): void {

		$eShop = $this->getJoinedShop();

		// Une seconde boutique du même animateur, avec le même participant
		$this->getJoinedShop();

		$response = $this->callApi('GET', 'shop/{id}/sharesList', get: ['id' => $eShop['id']]);

		$this->assertEquals([403, 'accept_read'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le participant ne lit pas la liste des participants');

		$response = $this->callApiAsOwner($eShop, 'GET', 'shop/{id}/sharesList', ['id' => $eShop['id']]);

		$this->assertEquals([200, 1, [$this->eStructure['id']]], [$response['status'], $response['body']['count'] ?? NULL, array_column($response['body']['list'] ?? [], 'structure')], 'l\'animateur lit les participants de cette boutique');

	}

	/** Les rayons sont réservés à l'animateur. */
	public function testDepartmentsListOnJoinedShopIsRefused(): void {

		$eShop = $this->getJoinedShop();
		$eDepartment = $this->createDepartment($eShop);

		$this->createDepartment($this->getJoinedShop());

		$response = $this->callApi('GET', 'shop/{id}/departmentsList', get: ['id' => $eShop['id']]);

		$this->assertEquals([403, 'accept_read'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le participant ne lit pas les rayons');

		$response = $this->callApiAsOwner($eShop, 'GET', 'shop/{id}/departmentsList', ['id' => $eShop['id']]);

		$this->assertEquals([200, 1, [$eDepartment['id']]], $this->readList($response), 'l\'animateur lit les rayons de cette boutique');

	}

	/** L'étal d'une boutique collective se lit par tous ceux qui y vendent, avec les catalogues des autres producteurs. */
	public function testRangesListOnJoinedShop(): void {

		$eShop = $this->getJoinedShop();
		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F3);

		if($this->assertDecorPresent($eStructureOther->notEmpty(), 'la troisième structure du décor') === FALSE) {
			return;
		}

		$this->joinAsProducer($eShop, $eStructureOther);

		$eRange = $this->createRange($eShop, $this->eStructure);
		$eRangeOther = $this->createRange($eShop, $eStructureOther);

		$this->createRange($this->getJoinedShop(), $this->eStructure);

		$response = $this->callApi('GET', 'shop/{id}/rangesList', get: ['id' => $eShop['id']]);

		$this->assertEquals([200, 2, [$eRange['id'], $eRangeOther['id']]], $this->readList($response), 'le catalogue de la structure et celui de l\'autre producteur, sans celui d\'une autre boutique');

	}

	/** Les créneaux d'une boutique collective se lisent par ses producteurs. */
	public function testDatesListOnJoinedShop(): void {

		$eShop = $this->getJoinedShop();

		$eDate = $this->createDate($eShop, Date::ACTIVE);
		$eDateClosed = $this->createDate($eShop, Date::CLOSED);

		$this->createDate($this->getJoinedShop(), Date::ACTIVE);

		$response = $this->callApi('GET', 'shop/{id}/datesList', get: ['id' => $eShop['id']]);

		$this->assertEquals([200, 2, [$eDate['id'], $eDateClosed['id']]], $this->readList($response), 'les dates de cette boutique, sans celle d\'une autre');

		$response = $this->callApi('GET', 'shop/{id}/datesList', get: ['id' => $eShop['id'], 'status' => Date::CLOSED]);

		$this->assertEquals([200, 1, [$eDateClosed['id']]], $this->readList($response), 'le filtre `status` ne garde que la date close');

	}

	public function testListFilterShared(): void {

		$eShop = $this->getOwnedShop();
		$eShopJoined = $this->getJoinedShop();

		$get = ['ids' => [$eShop['id'], $eShopJoined['id']]];

		$this->assertEquals([200, 1, [$eShopJoined['id']]], $this->readList($this->callApi('GET', 'shopList', get: $get + ['shared' => 1])), 'le filtre ne garde que la boutique collective');
		$this->assertEquals([200, 1, [$eShop['id']]], $this->readList($this->callApi('GET', 'shopList', get: $get + ['shared' => 0])), 'et à l\'inverse que la boutique personnelle');

	}

	/** Le filtre `status` sépare la boutique fermée de la boutique ouverte. */
	public function testListFilterStatus(): void {

		$eShop = $this->getOwnedShop();
		$eShopClosed = $this->getOwnedShop();

		Shop::model()->update($eShopClosed, ['status' => Shop::CLOSED]);

		$get = ['ids' => [$eShop['id'], $eShopClosed['id']]];

		$this->assertEquals([200, 1, [$eShop['id']]], $this->readList($this->callApi('GET', 'shopList', get: $get + ['status' => Shop::OPEN])), 'le filtre `status` ne garde que la boutique ouverte');
		$this->assertEquals([200, 1, [$eShopClosed['id']]], $this->readList($this->callApi('GET', 'shopList', get: $get + ['status' => Shop::CLOSED])), 'et à l\'inverse que la boutique fermée');

	}

	/** Les champs propres au partage n'apparaissent que sur une boutique collective. */
	public function testSharedFieldsOnPersonalShop(): void {

		$eShop = $this->getOwnedShop();

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([], array_values(array_intersect(['sharedGroup', 'sharedExport'], array_keys($response['body']))), 'une boutique personnelle ne rend aucun champ du partage');

	}

	/**
	 * Les réglages de l'animateur ne sortent que pour lui : un participant lit la boutique collective
	 * comme son écran la lui montre, sans e-mails de suivi, ni partage de la vente, ni les clients et
	 * groupes autorisés, qui sont ceux de l'animateur. La même boutique est relue par l'animateur, pour
	 * que seul le rôle départage les deux réponses.
	 */
	public function testOwnerSettingsAreHiddenFromParticipant(): void {

		$eShop = $this->getJoinedShop();

		$settings = ['emailNewSale', 'emailEndDate', 'limitCustomers', 'limitGroups', 'sharedGroup', 'sharedExport'];

		$response = $this->callApi('GET', 'shop/{id}', get: ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('participant', $response['body']['role']);
		$this->assertEquals([], array_values(array_intersect($settings, array_keys($response['body']))), 'shop/{id} du participant');

		$response = $this->callApi('GET', 'shopList', get: ['ids' => [$eShop['id']]]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([$eShop['id']], array_column($response['body']['list'], 'id'), 'shopList rend la boutique rejointe');
		$this->assertEquals([], array_values(array_intersect($settings, array_keys($response['body']['list'][0]))), 'shopList du participant');

		$response = $this->callApiAsOwner($eShop, 'GET', 'shop/{id}', ['id' => $eShop['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals('owner', $response['body']['role']);
		$this->assertEquals($settings, array_values(array_intersect($settings, array_keys($response['body']))), 'shop/{id} de l\'animateur');

	}

	/** Une boutique collective sans e-mail, plus ancienne que la règle, se relit et se modifie. */
	public function testTheReadShopWithoutEmail(): void {

		$get = ['id' => $this->createShop($this->eStructure, TRUE)['id']];
		$read = $this->callApi('GET', 'shop/{id}', get: $get)['body'];

		$this->assertEquals(NULL, $read['email'], 'la boutique du cas n\'a pas d\'e-mail');

		$response = $this->callApi('PUT', 'shop/{id}', body: ['name' => 'Boutique renommée'] + $read, get: $get);

		$this->assertEquals([200, 'Boutique renommée'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		$response = $this->callApi('PUT', 'shop/{id}', body: ['email' => 'boutique@example.org'] + $read, get: $get);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$response = $this->callApi('PUT', 'shop/{id}', body: ['email' => NULL] + $read, get: $get);

		$this->assertEquals([400, ['Shop::email.empty']], [$response['status'], array_column($response['body'], 'code')], 'l\'e-mail enregistré ne se retire pas');

	}

}
?>
